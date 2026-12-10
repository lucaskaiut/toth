<?php

namespace App\Integrations\AI;

use App\Core\AI\Contracts\AudioTranscriber;
use App\Modules\CompanyConfig\Domain\Services\CompanyConfigResolver;
use App\Modules\IntegrationLog\Domain\Services\IntegrationLogService;
use Illuminate\Support\Facades\Http;
use Throwable;

class OpenAiAudioTranscriber implements AudioTranscriber
{
    public function __construct(
        private readonly int $timeout,
        private readonly IntegrationLogService $integrationLogService,
    ) {}

    public function transcribe(string $binaryContent, string $mimeType, int $companyId): ?string
    {
        $config = new CompanyConfigResolver($companyId);
        $apiKey = trim((string) $config->get('ai.api_key', ''));

        if ($apiKey === '') {
            return null;
        }

        $baseUrl = rtrim((string) $config->get('ai.base_url', config('ai.default_base_url', 'https://api.openai.com/v1')), '/');
        $model = trim((string) $config->get('ai.transcription_model', config('ai.transcription_model', 'gpt-4o-mini-transcribe')));
        $extension = $this->extensionForMime($mimeType);

        try {
            $response = Http::timeout($this->timeout)
                ->withToken($apiKey)
                ->attach('file', $binaryContent, "audio.{$extension}", ['Content-Type' => $mimeType])
                ->post("{$baseUrl}/audio/transcriptions", [
                    'model' => $model !== '' ? $model : 'gpt-4o-mini-transcribe',
                    'language' => 'pt',
                ]);

            if ($response->failed()) {
                $this->integrationLogService->error(
                    integration: 'ai_audio_transcription',
                    action: 'transcribe',
                    message: 'Falha ao transcrever áudio via OpenAI.',
                    context: [
                        'status' => $response->status(),
                        'model' => $model,
                        'response' => $response->json() ?? $response->body(),
                    ],
                    companyId: $companyId,
                );

                return null;
            }

            $text = trim((string) ($response->json('text') ?? ''));

            return $text !== '' ? $text : null;
        } catch (Throwable $e) {
            $this->integrationLogService->error(
                integration: 'ai_audio_transcription',
                action: 'transcribe',
                message: 'Exceção ao transcrever áudio via OpenAI.',
                context: [
                    'error' => $e->getMessage(),
                ],
                companyId: $companyId,
            );

            return null;
        }
    }

    private function extensionForMime(string $mimeType): string
    {
        $normalized = strtolower(trim(explode(';', $mimeType)[0]));

        return match ($normalized) {
            'audio/ogg', 'audio/opus' => 'ogg',
            'audio/mpeg', 'audio/mp3' => 'mp3',
            'audio/mp4', 'audio/m4a' => 'm4a',
            'audio/wav', 'audio/x-wav' => 'wav',
            'audio/webm' => 'webm',
            default => 'ogg',
        };
    }
}
