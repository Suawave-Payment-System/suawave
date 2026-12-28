<?php

declare(strict_types=1);

namespace Suawave\Payment\Model;

use Suawave\Payment\Core\CallbackKeys;
use Suawave\Payment\Core\CurlTransport;
use Suawave\Payment\Core\GatewayClient;
use Suawave\Payment\Core\Networks;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class Config
{
    public const METHOD_CODE = 'suawave';
    public const LIVE_BASE_URL = 'https://api.suawave.com';
    public const TEST_BASE_URL = 'https://testapi.suawave.com';
    public const TEST_MODE_INFO_KEY = 'suawave_test_mode';
    public const COIN_CHOICE_KEY = 'suawave_coin_choice';
    public const CALLBACK_PATH = 'suawave/callback/index';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager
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

    public function isActive(?int $storeId = null): bool
    {
        return $this->value('active', $storeId) === '1';
    }

    public function testMode(?int $storeId = null): bool
    {
        return $this->value('test_mode', $storeId) === '1';
    }

    public function keyMode(): string
    {
        return $this->testMode() ? CallbackKeys::TEST : CallbackKeys::LIVE;
    }

    public function baseUrl(?int $storeId = null): string
    {
        return $this->testMode($storeId) ? self::TEST_BASE_URL : self::LIVE_BASE_URL;
    }

    public function wallets(?int $storeId = null): array
    {
        $wallets = [];
        foreach (Networks::fields() as $field) {
            $wallets[$field] = $this->value($field, $storeId);
        }
        return $wallets;
    }

    public function coins(?int $storeId = null): array
    {
        return Networks::coins($this->wallets($storeId));
    }

    public function pickCoin(string $chosen, ?int $storeId = null): ?string
    {
        return Networks::pick($this->wallets($storeId), $chosen);
    }

    public function walletFor(string $ticker, ?int $storeId = null): string
    {
        return Networks::walletFor($this->wallets($storeId), $ticker);
    }

    public function callbackBaseUrl(?int $storeId = null): string
    {
        $base = (string) $this->storeManager->getStore($storeId)->getBaseUrl(UrlInterface::URL_TYPE_LINK, true);
        return rtrim($base, '/') . '/' . self::CALLBACK_PATH;
    }

    public function callbackOrigin(?int $storeId = null): string
    {
        $store = $this->storeManager->getStore($storeId);
        return self::originOf((string) $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true));
    }

    public function legacyCallbackOrigin(?int $storeId = null): string
    {
        return self::originOf($this->value('external_origin', $storeId));
    }

    public static function originOf(string $url): string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    public function client(?int $storeId = null): GatewayClient
    {
        return new GatewayClient($this->baseUrl($storeId), new CurlTransport());
    }
}
