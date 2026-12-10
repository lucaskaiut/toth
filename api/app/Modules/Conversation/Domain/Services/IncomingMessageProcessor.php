<?php

namespace App\Modules\Conversation\Domain\Services;

use App\Core\AI\Contracts\AudioTranscriber;
use App\Core\Whatsapp\Contracts\WhatsAppClient;
use App\Core\Whatsapp\DTOs\IncomingWhatsAppMessage;
use App\Modules\CompanyConfig\Domain\Models\CompanyConfig;
use App\Modules\CompanyConfig\Domain\Services\CompanyConfigResolver;
use App\Modules\Conversation\Domain\Enums\MessageOrigin;
use App\Modules\Conversation\Domain\Jobs\DebouncedProcessConversationAiJob;
use App\Modules\Conversation\Domain\Services\ConversationAttendanceService;
use App\Modules\FollowUp\Domain\Services\FollowUpService;
use App\Modules\Lead\Domain\Services\LeadService;
use App\Modules\Lead\Domain\Services\PipelineStageService;
use App\Modules\Realtime\Events\MessageCreated;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class IncomingMessageProcessor
{
    public function __construct(
        private readonly WhatsAppClient $whatsAppClient,
        private readonly PipelineStageService $pipelineStageService,
        private readonly LeadService $leadService,
        private readonly ConversationService $conversationService,
        private readonly MessageService $messageService,
        private readonly ConversationAttendanceService $attendanceService,
        private readonly AudioTranscriber $audioTranscriber,
        private readonly FollowUpService $followUpService,
    ) {}

    public function handleWebhook(array $payload): void
    {
        $incoming = $this->whatsAppClient->parseWebhook($payload);

        if ($incoming === null) {
            return;
        }

        $this->processIncoming($incoming);
    }

    public function processIncoming(IncomingWhatsAppMessage $incoming): void
    {
        $companyId = CompanyConfig::query()
            ->whereIn('key', ['evolution.instance_name', 'whatsapp.meta.phone_number_id'])
            ->where('value', $incoming->instanceName)
            ->value('company_id');

        if ($companyId === null) {
            return;
        }

        $this->pipelineStageService->seedForCompany(
            \App\Modules\Company\Domain\Models\Company::query()->findOrFail($companyId),
        );

        $content = $this->resolveMessageContent($incoming, $companyId);

        DB::transaction(function () use ($incoming, $companyId, $content) {
            $lead = $this->leadService->findOrCreateByPhoneForCompany(
                $companyId,
                $incoming->phone,
                $incoming->senderName,
            );

            $conversation = $this->conversationService->findOrCreateForLeadId($lead->id, $companyId);

            $this->followUpService->cancelPendingForConversation($conversation->id, 'customer_replied');

            $message = $this->messageService->store(
                $conversation,
                MessageOrigin::Customer,
                $content,
            );

            broadcast(new MessageCreated($companyId, $message))->toOthers();
            broadcast(new \App\Modules\Realtime\Events\ConversationUpdated(
                $companyId,
                $conversation->fresh(['lead.pipelineStage']),
            ))->toOthers();

            DB::afterCommit(function () use ($conversation, $companyId) {
                $conversation->refresh();

                if (! $this->attendanceService->allowsAiProcessing($conversation)) {
                    return;
                }

                // Debounce fixo: aguarda N segundos sem novas mensagens do cliente antes de acionar a IA.
                $delaySeconds = max(0, (int) config('ai.debounce_seconds', 10));

                Cache::put(
                    "ai_debounce_until:{$companyId}:{$conversation->id}",
                    now()->addSeconds($delaySeconds),
                    $delaySeconds + 60,
                );

                // Job único por conversa: se já existir um job pendente, ele será reaproveitado
                // e irá "release" até atingir o debounce_until mais recente.
                DebouncedProcessConversationAiJob::dispatch($conversation->id, $companyId)->delay($delaySeconds);
            });
        });
    }

    private function resolveMessageContent(IncomingWhatsAppMessage $incoming, int $companyId): string
    {
        if ($incoming->mediaType !== 'audio' || $incoming->mediaId === null) {
            return $incoming->content;
        }

        if (! method_exists($this->whatsAppClient, 'downloadMedia')) {
            return $incoming->content;
        }

        try {
            $config = new CompanyConfigResolver($companyId);
            $accessToken = (string) $config->get('whatsapp.meta.access_token', '');
            $media = $this->whatsAppClient->downloadMedia(
                $incoming->mediaId,
                $accessToken !== '' ? $accessToken : null,
            );

            $transcription = $this->audioTranscriber->transcribe(
                $media['content'],
                $media['mime_type'] ?? ($incoming->mimeType ?: 'audio/ogg'),
                $companyId,
            );

            if ($transcription !== null && $transcription !== '') {
                return "[Áudio transcrito] {$transcription}";
            }
        } catch (Throwable) {
            // Mantém o conteúdo fallback caso o download ou a transcrição falhem.
        }

        return $incoming->content;
    }
}
