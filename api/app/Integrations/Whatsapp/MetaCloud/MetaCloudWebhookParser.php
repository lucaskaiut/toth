<?php

namespace App\Integrations\Whatsapp\MetaCloud;

use App\Core\Whatsapp\DTOs\IncomingWhatsAppMessage;

class MetaCloudWebhookParser
{
    public function parse(array $payload): ?IncomingWhatsAppMessage
    {
        if (($payload['object'] ?? null) !== 'whatsapp_business_account') {
            return null;
        }

        $entries = $payload['entry'] ?? null;
        if (! is_array($entries)) {
            return null;
        }

        foreach ($entries as $entry) {
            $changes = $entry['changes'] ?? null;
            if (! is_array($changes)) {
                continue;
            }

            foreach ($changes as $change) {
                if (($change['field'] ?? null) !== 'messages') {
                    continue;
                }

                $value = $change['value'] ?? null;
                if (! is_array($value)) {
                    continue;
                }

                $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');
                if ($phoneNumberId === '') {
                    continue;
                }

                $messages = $value['messages'] ?? null;
                if (! is_array($messages) || $messages === []) {
                    continue;
                }

                $message = $messages[0];
                if (! is_array($message)) {
                    continue;
                }

                $phone = preg_replace('/\D+/', '', (string) ($message['from'] ?? '')) ?? '';
                if ($phone === '') {
                    continue;
                }

                $senderName = null;
                $contacts = $value['contacts'] ?? [];
                if (is_array($contacts) && isset($contacts[0]['profile']['name'])) {
                    $senderName = (string) $contacts[0]['profile']['name'];
                }

                $externalId = isset($message['id']) ? (string) $message['id'] : null;
                $type = (string) ($message['type'] ?? '');

                if ($type === 'text') {
                    $content = trim((string) ($message['text']['body'] ?? ''));
                    if ($content === '') {
                        return null;
                    }

                    return new IncomingWhatsAppMessage(
                        instanceName: $phoneNumberId,
                        phone: $phone,
                        content: $content,
                        senderName: $senderName,
                        externalId: $externalId,
                    );
                }

                if ($type === 'audio') {
                    $mediaId = (string) ($message['audio']['id'] ?? '');
                    if ($mediaId === '') {
                        return null;
                    }

                    return new IncomingWhatsAppMessage(
                        instanceName: $phoneNumberId,
                        phone: $phone,
                        content: '[Áudio recebido]',
                        senderName: $senderName,
                        externalId: $externalId,
                        mediaId: $mediaId,
                        mediaType: 'audio',
                        mimeType: isset($message['audio']['mime_type']) ? (string) $message['audio']['mime_type'] : 'audio/ogg',
                    );
                }
            }
        }

        return null;
    }
}
