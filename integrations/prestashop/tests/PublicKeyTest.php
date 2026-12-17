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
    }

    public function testPostedKeyKeepsItsBackslashes(): void
    {
        $key = TestKeyPair::generate()->publicPem;
        self::assertSame(trim($key), PublicKey::posted(['KEY' => '"' . str_replace("\n", '\\n', $key) . '"'], 'KEY'));
        self::assertSame('', PublicKey::posted([], 'KEY'));
        self::assertSame('', PublicKey::posted(['KEY' => ['x']], 'KEY'));
    }

    public function testPrestashop817GetValueAndRawPostPreserveEscapedKey(): void
    {
        $key = TestKeyPair::generate()->publicPem;
        foreach ([$key, str_replace("\n", '\\n', $key), '"' . str_replace("\n", '\\n', $key) . '"'] as $pasted) {
            parse_str(http_build_query(['KEY' => $pasted]), $post);
            $delivered = urldecode(preg_replace('/((\%5C0+)|(\%00+))/i', '', urlencode($post['KEY'])));
            self::assertSame($pasted, $delivered);
            self::assertSame(trim($key), PublicKey::normalize($delivered));
            self::assertSame(trim($key), PublicKey::posted($post, 'KEY'));
        }
    }
}
