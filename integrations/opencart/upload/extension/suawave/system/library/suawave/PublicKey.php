<?php

declare(strict_types=1);

namespace Suawave;

final class PublicKey
{
    public static function normalize(string $value): string
    {
        $value = trim(str_replace('&quot;', '"', $value));
        if (strlen($value) >= 2 && $value[0] === '"' && substr($value, -1) === '"') {
            $value = substr($value, 1, -1);
        }
        return trim(str_replace(['\\r\\n', '\\n'], ["\n", "\n"], $value));
    }
}
