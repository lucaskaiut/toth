<?php

namespace App\Core\AI\Contracts;

interface AudioTranscriber
{
    public function transcribe(string $binaryContent, string $mimeType, int $companyId): ?string;
}
