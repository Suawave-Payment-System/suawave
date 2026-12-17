<?php

declare(strict_types=1);

namespace Suawave;

final class PublicKey
{
    public static function posted(array $post, string $name): string
    {
        return is_string($post[$name] ?? null) ? self::normalize($post[$name]) : '';
    }

    public static function normalize(string $value): string
    {
        $value = trim($value);
        if (strlen($value) >= 2 && $value[0] === '"' && substr($value, -1) === '"') {
            $value = substr($value, 1, -1);
        }
        return trim(str_replace(['\\r\\n', '\\n'], ["\n", "\n"], $value));
    }
}
