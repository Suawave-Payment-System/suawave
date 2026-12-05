<?php

declare(strict_types=1);

namespace Suawave;

final class TestMode
{
    public const BASE_URL = 'https://testapi.suawave.com';

    public static function enabled(mixed $setting): bool
    {
        return $setting === true || $setting === 1 || $setting === '1';
    }

    public static function baseUrl(bool $testMode, string $configuredBaseUrl): string
    {
        return $testMode ? self::BASE_URL : $configuredBaseUrl;
    }

    public static function publicKey(bool $testMode, string $livePublicKey, string $testPublicKey): string
    {
        return $testMode ? $testPublicKey : $livePublicKey;
    }

    public static function isTestCallback(array $fields): bool
    {
        return ($fields['livemode'] ?? null) === '0';
    }
}
