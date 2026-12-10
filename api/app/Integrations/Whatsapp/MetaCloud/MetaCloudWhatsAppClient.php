<?php

namespace App\Integrations\Whatsapp\MetaCloud;

use App\Core\Whatsapp\Contracts\WhatsAppClient;
use App\Core\Whatsapp\DTOs\CreateWhatsAppInstanceData;
use App\Core\Whatsapp\DTOs\CreateWhatsAppInstanceResult;
use App\Core\Whatsapp\DTOs\IncomingWhatsAppMessage;
use App\Core\Whatsapp\DTOs\OutgoingWhatsAppMessage;
use App\Core\Whatsapp\DTOs\SendMessageResult;
use App\Core\Whatsapp\DTOs\WhatsAppConnectResult;
use App\Core\Whatsapp\DTOs\WhatsAppConnectionStateResult;
use App\Modules\IntegrationLog\Domain\Services\IntegrationLogService;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class MetaCloudWhatsAppClient implements WhatsAppClient
{
    public function __construct(
        private readonly string $graphUrl,
        private readonly string $graphVersion,
        private readonly string $defaultAccessToken,
        private readonly int $timeout,
        private readonly MetaCloudWebhookParser $webhookParser,
        private readonly IntegrationLogService $integrationLogService,
    ) {}

    public function send(OutgoingWhatsAppMessage $message): SendMessageResult
    {
        $token = $message->accessToken ?: $this->defaultAccessToken;
        if ($token === '') {
            throw new RuntimeException('Meta WhatsApp Cloud API access token não configurado.');
        }

        $endpoint = "{$this->baseEndpoint()}/{$message->instanceName}/messages";
        $payload = $message->templateName !== null
            ? $this->buildTemplatePayload($message)
            : [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => preg_replace('/\D+/', '', $message->phone),
                'type' => 'text',
                'text' => [
                    'preview_url' => false,
                    'body' => $message->content,
                ],
            ];

        $response = $this->http($token)->post($endpoint, $payload);

        if ($response->failed()) {
            $this->integrationLogService->error(
                integration: 'meta_whatsapp_cloud',
                action: $message->templateName !== null ? 'send_template' : 'send_text',
                message: 'Falha ao enviar mensagem via Meta WhatsApp Cloud API.',
                context: [
                    'endpoint' => $endpoint,
                    'status' => $response->status(),
                    'response' => $response->json() ?? $response->body(),
                ],
            );
        }

        $response->throw();

        $data = $response->json() ?? [];
        $externalId = $data['messages'][0]['id'] ?? null;

        return new SendMessageResult(
            success: true,
            externalId: is_string($externalId) ? $externalId : null,
        );
    }

    public function parseWebhook(array $payload): ?IncomingWhatsAppMessage
    {
        return $this->webhookParser->parse($payload);
    }

    public function downloadMedia(string $mediaId, ?string $accessToken = null): array
    {
        $token = $accessToken ?: $this->defaultAccessToken;
        if ($token === '') {
            throw new RuntimeException('Meta WhatsApp Cloud API access token não configurado.');
        }

        $metaResponse = $this->http($token)->get("{$this->baseEndpoint()}/{$mediaId}");
        $metaResponse->throw();

        $mediaUrl = (string) ($metaResponse->json('url') ?? '');
        $mimeType = (string) ($metaResponse->json('mime_type') ?? 'audio/ogg');

        if ($mediaUrl === '') {
            throw new RuntimeException("URL de mídia não retornada pela Meta para {$mediaId}.");
        }

        $binaryResponse = Http::timeout($this->timeout)
            ->withToken($token)
            ->get($mediaUrl);
        $binaryResponse->throw();

        return [
            'content' => $binaryResponse->body(),
            'mime_type' => $mimeType,
        ];
    }

    public function createInstance(CreateWhatsAppInstanceData $data): CreateWhatsAppInstanceResult
    {
        return new CreateWhatsAppInstanceResult(
            instanceName: $data->instanceName,
            raw: ['provider' => 'meta_cloud'],
        );
    }

    public function connectInstance(string $instanceName): WhatsAppConnectResult
    {
        return new WhatsAppConnectResult(
            raw: ['provider' => 'meta_cloud', 'phone_number_id' => $instanceName],
        );
    }

    public function getConnectionState(string $instanceName): WhatsAppConnectionStateResult
    {
        return new WhatsAppConnectionStateResult(
            state: $instanceName !== '' ? 'open' : 'close',
            raw: ['provider' => 'meta_cloud', 'phone_number_id' => $instanceName],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTemplatePayload(OutgoingWhatsAppMessage $message): array
    {
        $template = [
            'name' => $message->templateName,
            'language' => [
                'code' => $message->templateLanguage ?: 'pt_BR',
            ],
        ];

        if ($message->templateComponents !== null && $message->templateComponents !== []) {
            $template['components'] = $message->templateComponents;
        }

        return [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => preg_replace('/\D+/', '', $message->phone),
            'type' => 'template',
            'template' => $template,
        ];
    }

    private function baseEndpoint(): string
    {
        return rtrim($this->graphUrl, '/').'/'.trim($this->graphVersion, '/');
    }

    private function http(string $token): PendingRequest
    {
        return Http::timeout($this->timeout)
            ->acceptJson()
            ->withToken($token);
    }
}
