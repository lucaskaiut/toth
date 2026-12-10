<?php

namespace App\Modules\CompanyConfig\Http\Resources;

use App\Modules\CompanyConfig\Domain\Models\CompanyConfig;
use App\Modules\CompanyConfig\Domain\Support\CompanyConfigSecret;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CompanyConfig */
class CompanyConfigResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isSecret = CompanyConfigSecret::isSecretKey($this->key);

        return [
            'key' => $this->key,
            'value' => $isSecret ? CompanyConfigSecret::mask($this->value) : $this->value,
            'type' => $this->type->value,
            'is_secret' => $isSecret,
        ];
    }
}
