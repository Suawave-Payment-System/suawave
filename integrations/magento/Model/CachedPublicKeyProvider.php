<?php

declare(strict_types=1);

namespace Suawave\Payment\Model;

use Suawave\Payment\Core\InvalidKeyException;
use Suawave\Payment\Core\PublicKeyProviderInterface;
use Magento\Framework\App\CacheInterface;

class CachedPublicKeyProvider implements PublicKeyProviderInterface
{
    private const CACHE_ID = 'suawave_gateway_callback_public_key';
    private const LIFETIME_SECONDS = 86400;

    public function __construct(
        private readonly Config $config,
        private readonly CacheInterface $cache
    ) {
    }

    public function current(): string
    {
        if ($this->config->testMode()) {
            return $this->testKey();
        }
        $cached = $this->cache->load(self::CACHE_ID);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        return $this->refresh();
    }

    public function refresh(): string
    {
        if ($this->config->testMode()) {
            return $this->testKey();
        }
        $key = $this->config->client()->publicKey();
        $this->cache->save($key, self::CACHE_ID, [], self::LIFETIME_SECONDS);
        return $key;
    }

    private function testKey(): string
    {
        $key = $this->config->testCallbackPublicKey();
        if (!str_contains($key, 'BEGIN PUBLIC KEY')) {
            throw new InvalidKeyException('test callback public key is not configured');
        }
        return $key;
    }
}
