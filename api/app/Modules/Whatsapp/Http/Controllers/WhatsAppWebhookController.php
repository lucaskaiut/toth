<?php

namespace App\Modules\Whatsapp\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Conversation\Domain\Services\IncomingMessageProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class WhatsAppWebhookController extends Controller
{
    public function __construct(
        private readonly IncomingMessageProcessor $incomingMessageProcessor,
    ) {}

    public function verify(Request $request): Response
    {
        $mode = (string) $request->query('hub_mode', $request->query('hub.mode', ''));
        $token = (string) $request->query('hub_verify_token', $request->query('hub.verify_token', ''));
        $challenge = (string) $request->query('hub_challenge', $request->query('hub.challenge', ''));

        $expectedToken = (string) config('whatsapp.meta.verify_token', '');

        if ($mode === 'subscribe' && $expectedToken !== '' && hash_equals($expectedToken, $token)) {
            return response($challenge, 200, ['Content-Type' => 'text/plain']);
        }

        return response('Forbidden', 403);
    }

    public function store(Request $request): JsonResponse
    {
        $metaAppSecret = (string) config('whatsapp.meta.app_secret', '');

        if ($metaAppSecret !== '' && $request->hasHeader('X-Hub-Signature-256')) {
            $signature = (string) $request->header('X-Hub-Signature-256', '');
            $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $metaAppSecret);

            if (! hash_equals($expected, $signature)) {
                return response()->json(['message' => 'Invalid signature'], 401);
            }
        } else {
            $expectedToken = (string) config('whatsapp.webhook_token');

            if ($expectedToken !== '') {
                $authorization = (string) $request->header('authorization', '');
                $valid = $authorization === $expectedToken
                    || $authorization === "Bearer {$expectedToken}"
                    || $authorization === 'Bearer '.$expectedToken;

                if (! $valid) {
                    return response()->json(['message' => 'Unauthorized'], 401);
                }
            }
        }

        $this->incomingMessageProcessor->handleWebhook($request->all());

        return response()->json(['status' => 'ok']);
    }
}
