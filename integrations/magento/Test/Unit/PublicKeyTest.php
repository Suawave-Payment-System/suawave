<?php

declare(strict_types=1);

namespace Suawave\Payment\Test\Unit;

use PHPUnit\Framework\TestCase;
use Suawave\Payment\Core\PublicKey;

final class PublicKeyTest extends TestCase
{
    public function testRealAndEscapedLineBreaksAndJsonQuotes(): void
    {
        $key = Fixtures::publicKey();
        foreach ([$key, str_replace("\n", '\\n', $key), '"' . str_replace("\n", '\\r\\n', $key) . '"'] as $pasted) {
            $normalized = PublicKey::normalize($pasted);
            self::assertSame(trim($key), $normalized);
            self::assertNotFalse(openssl_pkey_get_public($normalized));
        }
        self::assertSame('invalid', PublicKey::normalize('"invalid"'));
    }
}
