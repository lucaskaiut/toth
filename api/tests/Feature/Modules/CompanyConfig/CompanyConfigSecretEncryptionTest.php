<?php

namespace Tests\Feature\Modules\CompanyConfig;

use App\Models\User;
use App\Modules\Company\Domain\Models\Company;
use App\Modules\CompanyConfig\Domain\Models\CompanyConfig;
use App\Modules\CompanyConfig\Domain\Services\CompanyConfigResolver;
use App\Modules\CompanyConfig\Domain\Services\CompanyConfigService;
use App\Modules\CompanyConfig\Domain\Support\CompanyConfigSecret;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CompanyConfigSecretEncryptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_secret_configs_are_encrypted_at_rest_and_decrypted_by_resolver(): void
    {
        $company = Company::factory()->create();

        app(CompanyConfigService::class)->setManyForCompany($company->id, [
            'ai.api_key' => ['value' => 'sk-test-secret-1234', 'type' => 'string'],
            'whatsapp.meta.access_token' => ['value' => 'EAAG-meta-token-9876', 'type' => 'string'],
            'ai.model' => ['value' => 'gpt-4o-mini', 'type' => 'string'],
        ]);

        $rawAiKey = CompanyConfig::query()
            ->where('company_id', $company->id)
            ->where('key', 'ai.api_key')
            ->value('value');

        $rawMetaToken = CompanyConfig::query()
            ->where('company_id', $company->id)
            ->where('key', 'whatsapp.meta.access_token')
            ->value('value');

        $this->assertStringStartsWith(CompanyConfigSecret::PREFIX, (string) $rawAiKey);
        $this->assertNotSame('sk-test-secret-1234', $rawAiKey);
        $this->assertStringStartsWith(CompanyConfigSecret::PREFIX, (string) $rawMetaToken);

        $resolver = new CompanyConfigResolver($company->id);
        $this->assertSame('sk-test-secret-1234', $resolver->get('ai.api_key'));
        $this->assertSame('EAAG-meta-token-9876', $resolver->get('whatsapp.meta.access_token'));
        $this->assertSame('gpt-4o-mini', $resolver->get('ai.model'));
    }

    public function test_api_masks_secrets_and_preserves_original_when_masked_placeholder_is_sent(): void
    {
        $company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $company->id]);
        Sanctum::actingAs($user);

        app(CompanyConfigService::class)->setManyForCompany($company->id, [
            'ai.api_key' => ['value' => 'sk-live-secret-5678', 'type' => 'string'],
        ]);

        $response = $this->getJson('/api/company-configs');
        $response->assertOk();

        $item = collect($response->json('data'))->firstWhere('key', 'ai.api_key');
        $this->assertNotNull($item);
        $this->assertTrue($item['is_secret']);
        $this->assertSame('••••••••5678', $item['value']);

        $this->putJson('/api/company-configs', [
            'configs' => [
                ['key' => 'ai.api_key', 'value' => '••••••••5678', 'type' => 'string'],
                ['key' => 'ai.model', 'value' => 'gpt-4o-mini', 'type' => 'string'],
            ],
        ])->assertOk();

        $resolver = new CompanyConfigResolver($company->id);
        $this->assertSame('sk-live-secret-5678', $resolver->get('ai.api_key'));
        $this->assertSame('gpt-4o-mini', $resolver->get('ai.model'));
    }
}
