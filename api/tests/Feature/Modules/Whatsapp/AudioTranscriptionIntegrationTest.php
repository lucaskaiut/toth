<?php

namespace Tests\Feature\Modules\Whatsapp;

use App\Modules\Company\Domain\Models\Company;
use App\Modules\CompanyConfig\Domain\Enums\CompanyConfigType;
use App\Modules\CompanyConfig\Domain\Services\CompanyConfigService;
use App\Modules\Conversation\Domain\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AudioTranscriptionIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('whatsapp.driver', 'meta_cloud');
        config()->set('whatsapp.meta.graph_url', 'https://graph.facebook.com');
        config()->set('whatsapp.meta.graph_version', 'v21.0');
        config()->set('whatsapp.meta.app_secret', '');
    }

    public function test_incoming_audio_is_downloaded_and_transcribed_with_byok_openai(): void
    {
        Queue::fake();

        $company = Company::factory()->create();
        $configService = app(CompanyConfigService::class);
        $configService->setManyForCompany($company->id, [
            'whatsapp.meta.phone_number_id' => ['value' => '999000111', 'type' => CompanyConfigType::String->value],
            'whatsapp.meta.access_token' => ['value' => 'meta-token-xyz', 'type' => CompanyConfigType::String->value],
            'ai.api_key' => ['value' => 'sk-byok-audio-key', 'type' => CompanyConfigType::String->value],
        ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/media-audio-1' => Http::response([
                'url' => 'https://lookaside.fbsbx.com/audio/media-audio-1',
                'mime_type' => 'audio/ogg; codecs=opus',
            ], 200),
            'https://lookaside.fbsbx.com/audio/media-audio-1' => Http::response('FAKE-OGG-BINARY', 200, [
                'Content-Type' => 'audio/ogg',
            ]),
            'https://api.openai.com/v1/audio/transcriptions' => Http::response([
                'text' => 'Olá, gostaria de agendar uma consulta amanhã.',
            ], 200),
        ]);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '999000111'],
                        'contacts' => [['profile' => ['name' => 'Carlos']]],
                        'messages' => [[
                            'id' => 'wamid.audio.1',
                            'from' => '5511988887777',
                            'type' => 'audio',
                            'audio' => [
                                'id' => 'media-audio-1',
                                'mime_type' => 'audio/ogg; codecs=opus',
                            ],
                        ]],
                    ],
                ]],
            ]],
        ];

        $this->postJson('/api/webhooks/whatsapp', $payload)
            ->assertOk()
            ->assertJson(['status' => 'ok']);

        $message = Message::query()->latest('id')->first();
        $this->assertNotNull($message);
        $this->assertSame('[Áudio transcrito] Olá, gostaria de agendar uma consulta amanhã.', $message->content);

        Http::assertSent(fn ($request) => $request->url() === 'https://api.openai.com/v1/audio/transcriptions'
            && $request->hasHeader('Authorization', 'Bearer sk-byok-audio-key'));
    }

    public function test_incoming_audio_falls_back_gracefully_when_openai_key_is_missing(): void
    {
        Queue::fake();

        $company = Company::factory()->create();
        $configService = app(CompanyConfigService::class);
        $configService->setManyForCompany($company->id, [
            'whatsapp.meta.phone_number_id' => ['value' => '999000222', 'type' => CompanyConfigType::String->value],
            'whatsapp.meta.access_token' => ['value' => 'meta-token-xyz', 'type' => CompanyConfigType::String->value],
        ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/media-audio-2' => Http::response([
                'url' => 'https://lookaside.fbsbx.com/audio/media-audio-2',
                'mime_type' => 'audio/ogg',
            ], 200),
            'https://lookaside.fbsbx.com/audio/media-audio-2' => Http::response('FAKE-OGG-BINARY', 200),
        ]);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '999000222'],
                        'contacts' => [['profile' => ['name' => 'Ana']]],
                        'messages' => [[
                            'id' => 'wamid.audio.2',
                            'from' => '5511977776666',
                            'type' => 'audio',
                            'audio' => [
                                'id' => 'media-audio-2',
                                'mime_type' => 'audio/ogg',
                            ],
                        ]],
                    ],
                ]],
            ]],
        ];

        $this->postJson('/api/webhooks/whatsapp', $payload)->assertOk();

        $message = Message::query()->latest('id')->first();
        $this->assertNotNull($message);
        $this->assertSame('[Áudio recebido]', $message->content);
    }
}
