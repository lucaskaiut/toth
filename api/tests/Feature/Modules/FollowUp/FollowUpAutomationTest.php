<?php

namespace Tests\Feature\Modules\FollowUp;

use App\Core\Whatsapp\DTOs\IncomingWhatsAppMessage;
use App\Models\User;
use App\Modules\Company\Domain\Models\Company;
use App\Modules\CompanyConfig\Domain\Enums\CompanyConfigType;
use App\Modules\CompanyConfig\Domain\Services\CompanyConfigService;
use App\Modules\Conversation\Domain\Models\Conversation;
use App\Modules\Conversation\Domain\Models\Message;
use App\Modules\Conversation\Domain\Services\ConversationAttendanceService;
use App\Modules\Conversation\Domain\Services\IncomingMessageProcessor;
use App\Modules\FollowUp\Domain\Models\FollowUpSchedule;
use App\Modules\FollowUp\Domain\Services\FollowUpService;
use App\Modules\Lead\Domain\Services\LeadService;
use App\Modules\Lead\Domain\Services\PipelineStageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FollowUpAutomationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('whatsapp.driver', 'meta_cloud');
        config()->set('whatsapp.meta.graph_url', 'https://graph.facebook.com');
        config()->set('whatsapp.meta.graph_version', 'v21.0');
    }

    public function test_seeds_and_updates_d1_and_d3_rules_via_api(): void
    {
        $company = Company::factory()->create(['status' => 'active']);
        $user = User::factory()->create(['company_id' => $company->id]);
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/follow-ups/rules')->assertOk();
        $rules = $response->json('data');

        $this->assertCount(2, $rules);
        $this->assertSame(24, $rules[0]['delay_hours']);
        $this->assertSame('followup_d1', $rules[0]['template_name']);
        $this->assertSame(72, $rules[1]['delay_hours']);
        $this->assertSame('followup_d3', $rules[1]['template_name']);

        $this->putJson("/api/follow-ups/rules/{$rules[0]['id']}", [
            'template_name' => 'followup_d1_v2',
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('data.template_name', 'followup_d1_v2')
            ->assertJsonPath('data.is_active', false);
    }

    public function test_dispatches_due_followup_using_meta_template_message(): void
    {
        $company = Company::factory()->create(['status' => 'active']);
        $configService = app(CompanyConfigService::class);
        $configService->setManyForCompany($company->id, [
            'whatsapp.meta.phone_number_id' => ['value' => '555111222', 'type' => CompanyConfigType::String->value],
            'whatsapp.meta.access_token' => ['value' => 'meta-followup-token', 'type' => CompanyConfigType::String->value],
        ]);

        app(PipelineStageService::class)->seedForCompany($company);
        $lead = app(LeadService::class)->findOrCreateByPhoneForCompany($company->id, '5511999990001', 'João');
        $conversation = Conversation::query()->create([
            'company_id' => $company->id,
            'lead_id' => $lead->id,
        ]);

        $followUpService = app(FollowUpService::class);
        $scheduled = $followUpService->scheduleForConversation($conversation);
        $this->assertSame(2, $scheduled);

        // Torna apenas o D+1 vencido
        $d1 = FollowUpSchedule::query()->orderBy('scheduled_for')->firstOrFail();
        $d1->update(['scheduled_for' => now()->subMinute()]);

        Http::fake([
            'https://graph.facebook.com/v21.0/555111222/messages' => Http::response([
                'messages' => [['id' => 'wamid.followup.d1']],
            ], 200),
        ]);

        $sent = $followUpService->dispatchDue();
        $this->assertSame(1, $sent);

        $this->assertSame(FollowUpSchedule::STATUS_SENT, $d1->fresh()->status);
        $this->assertNotNull($d1->fresh()->sent_at);

        Http::assertSent(fn ($request) => $request['type'] === 'template'
            && $request['template']['name'] === 'followup_d1'
            && $request['template']['language']['code'] === 'pt_BR'
            && $request->hasHeader('Authorization', 'Bearer meta-followup-token'));

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'origin' => 'ai',
        ]);
    }

    public function test_cancels_pending_followups_on_customer_reply_and_human_handoff(): void
    {
        Queue::fake();

        $company = Company::factory()->create(['status' => 'active']);
        $configService = app(CompanyConfigService::class);
        $configService->setManyForCompany($company->id, [
            'whatsapp.meta.phone_number_id' => ['value' => '555111333', 'type' => CompanyConfigType::String->value],
        ]);

        app(PipelineStageService::class)->seedForCompany($company);
        $lead = app(LeadService::class)->findOrCreateByPhoneForCompany($company->id, '5511999990002', 'Maria');
        $conversation = Conversation::query()->create([
            'company_id' => $company->id,
            'lead_id' => $lead->id,
        ]);

        $followUpService = app(FollowUpService::class);
        $followUpService->scheduleForConversation($conversation);

        // Cliente responde -> cancela pendentes
        app(IncomingMessageProcessor::class)->processIncoming(new IncomingWhatsAppMessage(
            instanceName: '555111333',
            phone: '5511999990002',
            content: 'Voltei, pode agendar!',
        ));

        $this->assertSame(0, FollowUpSchedule::query()
            ->where('conversation_id', $conversation->id)
            ->where('status', FollowUpSchedule::STATUS_PENDING)
            ->count());
        $this->assertDatabaseHas('follow_up_schedules', [
            'conversation_id' => $conversation->id,
            'status' => FollowUpSchedule::STATUS_CANCELLED,
            'cancellation_reason' => 'customer_replied',
        ]);

        // Reagenda e faz handoff humano -> cancela pendentes
        $followUpService->scheduleForConversation($conversation->fresh());
        $this->assertSame(2, FollowUpSchedule::query()
            ->where('conversation_id', $conversation->id)
            ->where('status', FollowUpSchedule::STATUS_PENDING)
            ->count());

        app(ConversationAttendanceService::class)->handoffToHuman($conversation->fresh());

        $this->assertSame(0, FollowUpSchedule::query()
            ->where('conversation_id', $conversation->id)
            ->where('status', FollowUpSchedule::STATUS_PENDING)
            ->count());
        $this->assertDatabaseHas('follow_up_schedules', [
            'conversation_id' => $conversation->id,
            'status' => FollowUpSchedule::STATUS_CANCELLED,
            'cancellation_reason' => 'human_handoff',
        ]);
    }
}
