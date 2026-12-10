<?php

namespace App\Modules\CompanyConfig\Domain\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

final class CompanyConfigSecret
{
    public const PREFIX = 'enc::';

    public const MASK_PREFIX = '••••••••';

    /**
     * @var list<string>
     */
    private const SECRET_KEYS = [
        'ai.api_key',
        'whatsapp.meta.access_token',
        'whatsapp.meta.app_secret',
        'whatsapp.meta.verify_token',
    ];

    /**
     * @var list<string>
     */
    private const SECRET_SUFFIXES = [
        '.api_key',
        '.access_token',
        '.app_secret',
        '.verify_token',
        '.secret',
    ];

    public static function isSecretKey(string $key): bool
    {
        if (in_array($key, self::SECRET_KEYS, true)) {
            return true;
        }

        foreach (self::SECRET_SUFFIXES as $suffix) {
            if (str_ends_with($key, $suffix)) {
                return true;
            }
        }

        return false;
    }

    public static function encrypt(string $value): string
    {
        if ($value === '' || str_starts_with($value, self::PREFIX)) {
            return $value;
        }

        return self::PREFIX.Crypt::encryptString($value);
    }

    public static function decrypt(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        if (! str_starts_with($value, self::PREFIX)) {
            return $value;
        }

        $ciphertext = substr($value, strlen(self::PREFIX));

        try {
            return Crypt::decryptString($ciphertext);
        } catch (DecryptException) {
            return null;
        }
    }

    public static function mask(?string $storedValue): string
    {
        $plain = self::decrypt($storedValue);

        if ($plain === null || $plain === '') {
            return '';
        }

        if (strlen($plain) <= 4) {
            return self::MASK_PREFIX;
        }

        return self::MASK_PREFIX.substr($plain, -4);
    }

    public static function isMaskedPlaceholder(?string $value): bool
    {
        return is_string($value) && str_starts_with($value, self::MASK_PREFIX);
    }
}
