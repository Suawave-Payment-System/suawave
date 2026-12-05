<?php

declare(strict_types=1);

namespace Suawave;

use Configuration;

final class PrestashopPublicKeyProvider implements PublicKeyProvider
{
    public const SETTING = 'SUAWAVE_PUBKEY';
    public const TEST_SETTING = 'SUAWAVE_TEST_PUBKEY';

    public function __construct(private readonly GatewayClient $client, private readonly string $setting = self::SETTING)
    {
    }

    public function current(): string
    {
        $stored = Configuration::get($this->setting);
        if (is_string($stored) && $stored !== '') {
            return $stored;
        }
        return $this->refresh();
    }

    public function refresh(): string
    {
        $key = $this->client->publicKey();
        new SignatureVerifier($key);
        Configuration::updateValue($this->setting, $key);
        return $key;
    }
}
