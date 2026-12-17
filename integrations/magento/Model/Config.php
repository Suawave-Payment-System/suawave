<?php

declare(strict_types=1);

namespace Suawave\Payment\Model;

use Suawave\Payment\Core\CurlTransport;
use Suawave\Payment\Core\GatewayClient;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    public const METHOD_CODE = 'suawave';
    public const TEST_BASE_URL = 'https://testapi.suawave.com';
    public const TEST_MODE_INFO_KEY = 'suawave_test_mode';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function value(string $field, ?int $storeId = null): string
    {
        return trim((string) $this->scopeConfig->getValue(
            'payment/' . self::METHOD_CODE . '/' . $field,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
    }

    public function ticker(?int $storeId = null): string
    {
        return strtolower($this->value('ticker', $storeId));
    }

    public function callbackBaseUrl(?int $storeId = null): string
    {
        return rtrim($this->value('external_origin', $storeId), '/') . '/suawave/callback/index';
    }

    public function externalOrigin(?int $storeId = null): string
    {
        return rtrim($this->value('external_origin', $storeId), '/');
    }

    public function testMode(?int $storeId = null): bool
    {
        return $this->value('test_mode', $storeId) === '1';
    }

    public function baseUrl(?int $storeId = null): string
    {
        return $this->testMode($storeId) ? self::TEST_BASE_URL : $this->value('api_base_url', $storeId);
    }

    public function testCallbackPublicKey(): string
    {
        return \Suawave\Payment\Core\PublicKey::normalize($this->value('test_callback_public_key'));
    }

    public function client(?int $storeId = null): GatewayClient
    {
        return new GatewayClient($this->baseUrl($storeId), new CurlTransport());
    }
}
