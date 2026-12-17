<?php

declare(strict_types=1);

namespace Suawave\Tests;

use PHPUnit\Framework\TestCase;
use Suawave\PublicKey;

final class PublicKeyTest extends TestCase
{
    public function testRealAndEscapedLineBreaksAndJsonQuotes(): void
    {
        $key = TestKeyPair::generate()->publicPem;
        foreach ([$key, str_replace("\n", '\\n', $key), '"' . str_replace("\n", '\\r\\n', $key) . '"'] as $pasted) {
            $normalized = PublicKey::normalize($pasted);
            self::assertSame(trim($key), $normalized);
            self::assertNotFalse(openssl_pkey_get_public($normalized));
        }
        self::assertSame('invalid', PublicKey::normalize('"invalid"'));
        self::assertSame('invalid', PublicKey::normalize('&quot;invalid&quot;'));
    }

    public function testOpenCart4023CleanedPostPreservesEscapedKey(): void
    {
        $key = TestKeyPair::generate()->publicPem;
        foreach ([$key, str_replace("\n", '\\n', $key), '"' . str_replace("\n", '\\n', $key) . '"'] as $pasted) {
            $delivered = trim(htmlspecialchars($pasted, ENT_COMPAT, 'UTF-8'));
            $normalized = PublicKey::normalize($delivered);
            self::assertSame(trim($key), $normalized);
            self::assertNotFalse(openssl_pkey_get_public($normalized));
        }
    }
}
