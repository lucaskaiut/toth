<?php

namespace App\Modules\Company\Domain\Services;

use App\Core\Whatsapp\Contracts\WhatsAppClient;
use App\Modules\Company\Domain\Enums\CompanyStatus;
use App\Modules\Company\Domain\Models\Company;
use App\Modules\CompanyConfig\Domain\Services\CompanyConfigResolver;
use RuntimeException;

class CompanyWhatsAppSetupService
{
    public function __construct(
        private readonly WhatsAppClient $whatsAppClient,
    ) {}

    public function connect(Company $company): array
    {
        $config = new CompanyConfigResolver($company->id);
        $driver = (string) $config->get('whatsapp.driver', config('whatsapp.driver', 'evolution'));

        if ($driver === 'meta_cloud') {
            $phoneNumberId = (string) $config->get('whatsapp.meta.phone_number_id', '');
            $hasToken = (string) $config->get('whatsapp.meta.access_token', '') !== '';

            return [
                'provider' => 'meta_cloud',
                'instance_name' => $phoneNumberId,
                'pairing_code' => null,
                'code' => null,
                'base64' => null,
                'configured' => $phoneNumberId !== '' && $hasToken,
            ];
        }

        $instanceName = $this->resolveInstanceName($company);

        $result = $this->whatsAppClient->connectInstance($instanceName);

        if (! $result->success) {
            throw new RuntimeException($result->error ?? 'Não foi possível obter dados de conexão.');
        }

        return [
            'provider' => 'evolution',
            'instance_name' => $instanceName,
            'pairing_code' => $result->pairingCode,
            'code' => $result->code,
            'base64' => $result->base64,
            'configured' => true,
        ];
    }

    public function connectionState(Company $company): array
    {
        $config = new CompanyConfigResolver($company->id);
        $driver = (string) $config->get('whatsapp.driver', config('whatsapp.driver', 'evolution'));

        if ($driver === 'meta_cloud') {
            $phoneNumberId = (string) $config->get('whatsapp.meta.phone_number_id', '');
            $hasToken = (string) $config->get('whatsapp.meta.access_token', '') !== '';
            $connected = $phoneNumberId !== '' && $hasToken;

            if ($connected && $company->status !== CompanyStatus::Active) {
                $company->update(['status' => CompanyStatus::Active]);
            }

            return [
                'provider' => 'meta_cloud',
                'instance_name' => $phoneNumberId,
                'state' => $connected ? 'open' : 'pending_credentials',
                'connected' => $connected,
                'company_status' => $company->fresh()->status->value,
            ];
        }

        $instanceName = $this->resolveInstanceName($company);
        $result = $this->whatsAppClient->getConnectionState($instanceName);

        if (! $result->success) {
            throw new RuntimeException($result->error ?? 'Não foi possível consultar status da conexão.');
        }

        $connected = $result->isConnected();

        if ($connected && $company->status !== CompanyStatus::Active) {
            $company->update(['status' => CompanyStatus::Active]);
        }

        return [
            'provider' => 'evolution',
            'instance_name' => $instanceName,
            'state' => $result->state,
            'connected' => $connected,
            'company_status' => $company->fresh()->status->value,
        ];
    }

    private function resolveInstanceName(Company $company): string
    {
        $config = new CompanyConfigResolver($company->id);
        $instanceName = (string) $config->get('evolution.instance_name', '');

        if ($instanceName === '') {
            throw new RuntimeException('Instância WhatsApp não provisionada para esta empresa.');
        }

        return $instanceName;
    }
}
