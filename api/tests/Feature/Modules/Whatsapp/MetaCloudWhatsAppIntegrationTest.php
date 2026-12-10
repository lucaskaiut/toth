<?php

namespace Tests\Feature\Modules\Whatsapp;

use App\Core\Whatsapp\Contracts\WhatsAppClient;
use App\Core\Whatsapp\DTOs\OutgoingWhatsAppMessage;
use App\Integrations\Whatsapp\MetaCloud\MetaCloudWebhookParser;
use App\Integrations\Whatsapp\MetaCloud\MetaCloudWhatsAppClient;
use App\Modules\Company\Domain\Models\Company;
use App\Modules\CompanyConfig\Domain\Services\CompanyConfigService;
use App\Modules\Conversation\Domain\Models\Message;
use App\Modules\IntegrationLog\Domain\Services\IntegrationLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MetaCloudWhatsAppIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_meta_webhook_verification_handshake(): void
    {
        config()->set('whatsapp.meta.verify_token', 'nox-verify-secret');

        $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=nox-verify-secret&hub.challenge=123456')
            ->assertOk()
            ->assertSee('123456');

        $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=123456')
            ->assertStatus(403);
    }

    public function test_meta_webhook_verifies_hmac_signature_and_processes_incoming_text(): void
    {
        $company = Company::factory()->create();

        app(CompanyConfigService::class)->setManyForCompany($company->id, [
            'whatsapp.meta.phone_number_id' => ['value' => '9988776655', 'type' => 'string'],
        ]);

        config()->set('whatsapp.driver', 'meta_cloud');
        config()->set('whatsapp.meta.app_secret', 'meta-app-secret-xyz');
        $this->app->forgetInstance(WhatsAppClient::class);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'waba-1',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '9988776655'],
                        'contacts' => [['profile' => ['name' => 'Maria Silva']]],
                        'messages' => [[
                            'from' => '5511999998888',
                            'id' => 'wamid.test.1',
                            'type' => 'text',
                            'text' => ['body' => 'Olá, quero um orçamento'],
                        ]],
                    ],
                ]],
            ]],
        ];

        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $validSig = 'sha256='.hash_hmac('sha256', $raw, 'meta-app-secret-xyz');

        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=invalid',
        ], $raw)->assertStatus(401);

        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $validSig,
        ], $raw)->assertOk();

        $this->assertDatabaseHas('leads', [
            'company_id' => $company->id,
            'phone' => '5511999998888',
            'name' => 'Maria Silva',
        ]);

        $this->assertSame(1, Message::query()->where('content', 'Olá, quero um orçamento')->count());
    }

    public function test_meta_webhook_parser_handles_audio_message(): void
    {
        $parser = new MetaCloudWebhookParser;

        $incoming = $parser->parse([
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '112233'],
                        'contacts' => [['profile' => ['name' => 'João']]],
                        'messages' => [[
                            'from' => '5541988887777',
                            'id' => 'wamid.audio.1',
                            'type' => 'audio',
                            'audio' => ['id' => 'media-audio-99', 'mime_type' => 'audio/ogg; codecs=opus'],
                        ]],
                    ],
                ]],
            ]],
        ]);

        $this->assertNotNull($incoming);
        $this->assertSame('112233', $incoming->instanceName);
        $this->assertSame('5541988887777', $incoming->phone);
        $this->assertSame('audio', $incoming->mediaType);
        $this->assertSame('media-audio-99', $incoming->mediaId);
        $this->assertSame('audio/ogg; codecs=opus', $incoming->mimeType);
    }

    public function test_meta_cloud_client_sends_text_and_template_messages(): void
    {
        Http::fake([
            'https://graph.facebook.com/v22.0/12345/messages' => Http::response([
                'messages' => [['id' => 'wamid.sent.1']],
            ], 200),
        ]);

        $client = new MetaCloudWhatsAppClient(
            graphUrl: 'https://graph.facebook.com',
            graphVersion: 'v22.0',
            defaultAccessToken: 'fallback-token',
            timeout: 10,
            webhookParser: new MetaCloudWebhookParser,
            integrationLogService: app(IntegrationLogService::class),
        );

        $textResult = $client->send(new OutgoingWhatsAppMessage(
            phone: '5511999990000',
            content: 'Oi!',
            instanceName: '12345',
            accessToken: 'company-token-1',
        ));

        $this->assertSame('wamid.sent.1', $textResult->externalId);

        $templateResult = $client->send(new OutgoingWhatsAppMessage(
            phone: '5511999990000',
            content: '',
            instanceName: '12345',
            templateName: 'followup_d1',
            templateLanguage: 'pt_BR',
            accessToken: 'company-token-1',
        ));

        $this->assertSame('wamid.sent.1', $templateResult->externalId);

        Http::assertSentCount(2);
    }
}
