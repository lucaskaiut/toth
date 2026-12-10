<?php

namespace App\Modules\FollowUp\Domain\Services;

use App\Core\Whatsapp\Contracts\WhatsAppClient;
use App\Core\Whatsapp\DTOs\OutgoingWhatsAppMessage;
use App\Modules\CompanyConfig\Domain\Services\CompanyConfigResolver;
use App\Modules\Conversation\Domain\Enums\MessageOrigin;
use App\Modules\Conversation\Domain\Models\Conversation;
use App\Modules\Conversation\Domain\Services\MessageService;
use App\Modules\FollowUp\Domain\Models\FollowUpRule;
use App\Modules\FollowUp\Domain\Models\FollowUpSchedule;
use App\Modules\Realtime\Events\MessageCreated;
use Illuminate\Support\Collection;
use Throwable;

class FollowUpService
{
    public function __construct(
        private readonly WhatsAppClient $whatsAppClient,
        private readonly MessageService $messageService,
    ) {}

    /**
     * @return Collection<int, FollowUpRule>
     */
    public function seedDefaultRulesForCompany(int $companyId): Collection
    {
        $existing = FollowUpRule::query()
            ->where('company_id', $companyId)
            ->orderBy('position')
            ->orderBy('delay_hours')
            ->get();

        if ($existing->isNotEmpty()) {
            return $existing;
        }

        $defaults = [
            [
                'name' => 'Follow-up D+1',
                'delay_hours' => 24,
                'template_name' => 'followup_d1',
                'template_language' => 'pt_BR',
                'message_content' => 'Olá! Passando para saber se ainda posso ajudar com o seu atendimento.',
                'is_active' => true,
                'position' => 1,
            ],
            [
                'name' => 'Follow-up D+3',
                'delay_hours' => 72,
                'template_name' => 'followup_d3',
                'template_language' => 'pt_BR',
                'message_content' => 'Olá! Caso ainda tenha interesse, estamos à disposição por aqui.',
                'is_active' => true,
                'position' => 2,
            ],
        ];

        $created = collect();
        foreach ($defaults as $item) {
            $created->push(FollowUpRule::query()->create([
                'company_id' => $companyId,
                ...$item,
            ]));
        }

        return $created;
    }

    public function scheduleForConversation(Conversation $conversation): int
    {
        if ($conversation->attendance_status !== null && ! $conversation->attendance_status->allowsAiProcessing()) {
            return 0;
        }

        $this->cancelPendingForConversation($conversation->id, 'rescheduled');

        $rules = $this->seedDefaultRulesForCompany($conversation->company_id)
            ->filter(fn (FollowUpRule $rule) => $rule->is_active);

        $count = 0;
        $now = now();

        foreach ($rules as $rule) {
            FollowUpSchedule::query()->create([
                'company_id' => $conversation->company_id,
                'conversation_id' => $conversation->id,
                'lead_id' => $conversation->lead_id,
                'follow_up_rule_id' => $rule->id,
                'status' => FollowUpSchedule::STATUS_PENDING,
                'scheduled_for' => $now->copy()->addHours($rule->delay_hours),
            ]);
            $count++;
        }

        return $count;
    }

    public function cancelPendingForConversation(int $conversationId, string $reason): int
    {
        return FollowUpSchedule::query()
            ->where('conversation_id', $conversationId)
            ->where('status', FollowUpSchedule::STATUS_PENDING)
            ->update([
                'status' => FollowUpSchedule::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ]);
    }

    public function dispatchDue(): int
    {
        $due = FollowUpSchedule::query()
            ->where('status', FollowUpSchedule::STATUS_PENDING)
            ->where('scheduled_for', '<=', now())
            ->with(['rule', 'conversation.lead'])
            ->orderBy('scheduled_for')
            ->get();

        $sentCount = 0;

        foreach ($due as $schedule) {
            $conversation = $schedule->conversation;
            $rule = $schedule->rule;

            if ($conversation === null || $rule === null || ! $rule->is_active) {
                $schedule->update([
                    'status' => FollowUpSchedule::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                    'cancellation_reason' => 'rule_inactive',
                ]);
                continue;
            }

            if ($conversation->attendance_status !== null && ! $conversation->attendance_status->allowsAiProcessing()) {
                $schedule->update([
                    'status' => FollowUpSchedule::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                    'cancellation_reason' => 'attendance_changed',
                ]);
                continue;
            }

            try {
                $config = new CompanyConfigResolver($schedule->company_id);
                $metaPhoneNumberId = (string) $config->get('whatsapp.meta.phone_number_id', '');
                $instanceName = $metaPhoneNumberId !== ''
                    ? $metaPhoneNumberId
                    : (string) $config->get('evolution.instance_name', '');

                if ($instanceName === '') {
                    throw new \RuntimeException('Instância WhatsApp não configurada para envio de follow-up.');
                }

                $accessToken = $metaPhoneNumberId !== ''
                    ? (string) $config->get('whatsapp.meta.access_token', '')
                    : '';

                $this->whatsAppClient->send(new OutgoingWhatsAppMessage(
                    phone: $conversation->lead->phone,
                    content: $rule->message_content,
                    instanceName: $instanceName,
                    templateName: $rule->template_name ?: null,
                    templateLanguage: $rule->template_language ?: 'pt_BR',
                    accessToken: $accessToken !== '' ? $accessToken : null,
                ));

                $message = $this->messageService->store(
                    $conversation,
                    MessageOrigin::Ai,
                    $rule->message_content,
                );

                broadcast(new MessageCreated($schedule->company_id, $message))->toOthers();

                $schedule->update([
                    'status' => FollowUpSchedule::STATUS_SENT,
                    'sent_at' => now(),
                    'error_message' => null,
                ]);

                $sentCount++;
            } catch (Throwable $e) {
                $schedule->update([
                    'status' => FollowUpSchedule::STATUS_FAILED,
                    'error_message' => $e->getMessage(),
                ]);
            }
        }

        return $sentCount;
    }
}
