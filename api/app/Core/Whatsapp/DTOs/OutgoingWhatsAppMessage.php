<?php

namespace App\Core\Whatsapp\DTOs;

readonly class OutgoingWhatsAppMessage
{
    /**
     * @param  array<int, array<string, mixed>>|null  $templateComponents
     */
    public function __construct(
        public string $phone,
        public string $content,
        public string $instanceName,
        public ?string $templateName = null,
        public ?string $templateLanguage = 'pt_BR',
        public ?array $templateComponents = null,
        public ?string $accessToken = null,
    ) {}
}
