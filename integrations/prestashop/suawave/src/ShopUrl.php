<?php

declare(strict_types=1);

namespace Suawave;

final class ShopUrl
{
    private function __construct()
    {
    }

    public static function origin(string $baseUrl): string
    {
        $parts = parse_url(trim($baseUrl));
        if (!is_array($parts) || ($parts['host'] ?? '') === '') {
            return '';
        }
        return 'https://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    public static function signedOrigin(string $url): string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || ($parts['host'] ?? '') === '') {
            return '';
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return '';
        }
        return $scheme . '://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    public static function base(string $baseUrl): string
    {
        $origin = self::origin($baseUrl);
        if ($origin === '') {
            return '';
        }
        $path = (string) (parse_url(trim($baseUrl), PHP_URL_PATH) ?? '');
        return $origin . '/' . ltrim(rtrim($path, '/') . '/', '/');
    }
}
