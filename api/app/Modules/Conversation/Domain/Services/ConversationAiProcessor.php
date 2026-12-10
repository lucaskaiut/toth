<?php

namespace App\Modules\Conversation\Domain\Services;

use App\Core\AI\Contracts\AiClient;
use App\Core\AI\DTOs\AiChatRequest;
use App\Core\Whatsapp\Contracts\WhatsAppClient;
use App\Core\Whatsapp\DTOs\OutgoingWhatsAppMessage;
use App\Modules\CompanyConfig\Domain\Services\CompanyAiConfigResolver;
use App\Modules\CompanyConfig\Domain\Services\CompanyConfigResolver;
use App\Modules\Conversation\Domain\Enums\MessageOrigin;
use App\Modules\Conversation\Domain\Models\Conversation;
use App\Modules\ExternalIntegration\Domain\Services\ExternalToolService;
use App\Modules\FollowUp\Domain\Services\FollowUpService;
use App\Modules\IntegrationLog\Domain\Services\IntegrationLogService;
use App\Modules\Lead\Domain\Services\LeadService;
use App\Modules\Realtime\Events\LeadStageChanged;
use App\Modules\Realtime\Events\MessageCreated;
use Illuminate\Support\Facades\DB;

class ConversationAiProcessor
{
    public function __construct(
        private readonly ConversationContextBuilder $contextBuilder,
        private readonly MessageService $messageService,
        private readonly ConversationService $conversationService,
        private readonly LeadService $leadService,
        private readonly AiClient $aiClient,
        private readonly CompanyAiConfigResolver $companyAiConfigResolver,
        private readonly ConversationAiToolRunner $conversationAiToolRunner,
        private readonly ExternalToolService $externalToolService,
        private readonly IntegrationLogService $integrationLogService,
        private readonly ConversationAttendanceService $attendanceService,
        private readonly WhatsAppClient $whatsAppClient,
        private readonly FollowUpService $followUpService,
    ) {}

    public function process(Conversation $conversation): void
    {
        $conversation->loadMissing('lead');

        if (! $conversation->attendance_status->allowsAiProcessing()) {
            return;
        }

        $companyId = $conversation->company_id;
        $aiConfig = $this->companyAiConfigResolver->resolve($companyId);

        if (! $aiConfig->isConfigured()) {
            return;
        }

        $config = new CompanyConfigResolver($companyId);
        $messages = $this->contextBuilder->build($conversation);
        $hasExternalTools = $this->externalToolService->connectionForCompany($companyId) !== null;

        $this->integrationLogService->info(
            integration: 'ai',
            action: 'process',
            message: $hasExternalTools ? 'Processamento com ferramentas externas' : 'Processamento sem ferramentas externas',
            context: [
                'conversation_id' => $conversation->id,
                'model' => $aiConfig->model,
            ],
            companyId: $companyId,
        );

        $chatRequest = new AiChatRequest(
            baseUrl: $aiConfig->baseUrl,
            model: $aiConfig->model,
            apiKey: $aiConfig->apiKey,
            messages: $messages,
            companyId: $companyId,
        );

        if ($hasExternalTools) {
            try {
                $aiResponse = $this->conversationAiToolRunner->run(
                    $companyId,
                    $aiConfig->baseUrl,
                    $aiConfig->model,
                    $aiConfig->apiKey,
                    $messages,
                );
            } catch (\Throwable $exception) {
                $this->integrationLogService->error(
                    integration: 'external:tools',
                    action: 'conversation_run',
                    message: $exception->getMessage(),
                    companyId: $companyId,
                );

                $aiResponse = $this->aiClient->chat($chatRequest);
            }
        } else {
            $aiResponse = $this->aiClient->chat($chatRequest);
        }

        if ($aiResponse->isGenericFallback) {
            $this->integrationLogService->info(
                integration: 'ai',
                action: 'fallback_message',
                message: 'Fallback genérico aplicado na resposta da IA',
                context: [
                    'conversation_id' => $conversation->id,
                    'parse_note' => $aiResponse->parseNote,
                ],
                companyId: $companyId,
            );
        }

        DB::transaction(function () use ($conversation, $aiResponse, $companyId, $config) {
            $this->conversationService->updateSummary($conversation, $aiResponse->summary);

            $previousStageId = $conversation->lead->pipeline_stage_id;
            $lead = $this->leadService->moveToStageBySlugForAi($conversation->lead, $aiResponse->suggestedStage);
            $conversation->setRelation('lead', $lead);

            $shouldPersistMessage = $aiResponse->shouldReply
                && $aiResponse->message !== ''
                && ! $aiResponse->isGenericFallback;

            if ($shouldPersistMessage) {
                $aiMessage = $this->messageService->store(
                    $conversation,
                    MessageOrigin::Ai,
                    $aiResponse->message,
                );

                broadcast(new MessageCreated($companyId, $aiMessage))->toOthers();
                $this->sendWhatsApp($lead->phone, $aiResponse->message, $config);

                if (! $aiResponse->requiresHandoff) {
                    $this->followUpService->scheduleForConversation($conversation);
                }
            }

            broadcast(new \App\Modules\Realtime\Events\ConversationUpdated($companyId, $conversation->fresh(['lead.pipelineStage'])))->toOthers();

            if ($previousStageId !== $lead->pipeline_stage_id) {
                broadcast(new LeadStageChanged($companyId, $lead))->toOthers();
            }
        });

        if ($aiResponse->requiresHandoff) {
            $this->integrationLogService->info(
                integration: 'ai',
                action: 'handoff_applied',
                message: 'Conversa encaminhada para atendimento humano.',
                context: [
                    'conversation_id' => $conversation->id,
                ],
                companyId: $companyId,
            );

            $this->attendanceService->handoffToHuman($conversation->fresh(['lead.pipelineStage']));
        }
    }

    private function sendWhatsApp(string $phone, string $content, CompanyConfigResolver $config): void
    {
        $metaPhoneNumberId = (string) $config->get('whatsapp.meta.phone_number_id', '');
        $instanceName = $metaPhoneNumberId !== ''
            ? $metaPhoneNumberId
            : (string) $config->get('evolution.instance_name', '');

        if ($instanceName === '') {
            return;
        }

        $accessToken = $metaPhoneNumberId !== ''
            ? (string) $config->get('whatsapp.meta.access_token', '')
            : '';

        $this->whatsAppClient->send(new OutgoingWhatsAppMessage(
            phone: $phone,
            content: $content,
            instanceName: $instanceName,
            accessToken: $accessToken !== '' ? $accessToken : null,
        ));
    }
}
