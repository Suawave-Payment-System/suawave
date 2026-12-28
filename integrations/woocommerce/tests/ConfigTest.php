<?php

declare(strict_types=1);

require_once __DIR__ . '/Support/BlocksStubs.php';

use PHPUnit\Framework\TestCase;
use Suawave\CallbackKeys;
use Suawave\GatewayClient;
use Suawave\Config;

final class ConfigTest extends TestCase
{
    private const TRON = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
    private const EVM = '0x55d398326f99059fF775485246999027B3197955';

    private function configure(array $settings): void
    {
        $GLOBALS['suawave_test_options'][Config::OPTION] = $settings;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['suawave_test_options'][Config::OPTION]);
    }

    public function testLiveModeAlwaysUsesTheProductionApiEvenWithALegacyBaseUrl(): void
    {
        $this->configure(['api_base_url' => 'https://gw.example']);
        self::assertFalse(Config::testMode());
        self::assertSame('https://api.suawave.com', Config::baseUrl());
        $this->configure([]);
        self::assertSame('https://api.suawave.com', Config::baseUrl());
    }

    public function testTestModeUsesTheTestApi(): void
    {
        $this->configure(['test_mode' => 'yes', 'api_base_url' => 'https://gw.example']);
        self::assertTrue(Config::testMode());
        self::assertSame('https://testapi.suawave.com', Config::baseUrl());
    }

    public function testTrustedOriginComesFromTheHomeUrlAndIgnoresTheLegacyOrigin(): void
    {
        $this->configure(['external_origin' => 'https://proxy.example']);
        self::assertSame('https://shop.example', Config::trustedOrigin());
    }

    public function testKeysAreCachedSeparatelyForLiveAndTestMode(): void
    {
        self::assertSame('suawave_callback_key_live', CallbackKeys::optionName(false));
        self::assertSame('suawave_callback_key_test', CallbackKeys::optionName(true));
    }

    public function testMigrationMapsTheTronPayoutAddressAndDropsLegacyFields(): void
    {
        $legacy = [
            'enabled' => 'yes', 'title' => 'Pay with Suawave (USDT)', 'description' => 'Old text', 'test_mode' => 'yes',
            'api_base_url' => 'https://api.suawave.com', 'ticker' => 'trc20/usdt', 'payout_address' => self::TRON,
            'callback_public_key' => 'LIVE', 'test_callback_public_key' => 'TEST', 'external_origin' => '', 'price_mode' => 'same',
        ];
        $migrated = Config::migrate($legacy);
        self::assertSame([
            'enabled' => 'yes', 'title' => Config::DEFAULT_TITLE, 'description' => 'Old text', 'test_mode' => 'yes', 'wallet_tron' => self::TRON,
        ], $migrated);
        self::assertSame($migrated, Config::migrate($migrated));
    }

    public function testMigrationMapsEveryLegacyTickerToItsNetwork(): void
    {
        self::assertSame(self::EVM, Config::migrate(['ticker' => 'bep20/usdc', 'payout_address' => self::EVM])['wallet_bsc']);
        self::assertSame(self::EVM, Config::migrate(['ticker' => 'bep20/usdt', 'payout_address' => self::EVM])['wallet_bsc']);
        self::assertSame(self::EVM, Config::migrate(['ticker' => 'erc20/usdt', 'payout_address' => self::EVM])['wallet_eth']);
        self::assertSame(self::TRON, Config::migrate(['payout_address' => self::TRON])['wallet_tron']);
        self::assertSame(self::TRON, Config::migrate(['ticker' => ' TRC20/USDT ', 'payout_address' => ' ' . self::TRON . ' '])['wallet_tron']);
        self::assertSame([], Config::migrate(['ticker' => 'btc/btc', 'payout_address' => 'bc1q']));
    }

    public function testMigrationKeepsAWalletTheMerchantAlreadySetAndACustomTitle(): void
    {
        $migrated = Config::migrate(['wallet_tron' => 'TKeep', 'ticker' => 'trc20/usdt', 'payout_address' => self::TRON, 'title' => 'Crypto']);
        self::assertSame('TKeep', $migrated['wallet_tron']);
        self::assertSame('Crypto', $migrated['title']);
    }

    public function testUpgradeRewritesTheStoredOptionOnceAndARunningShopKeepsItsCoin(): void
    {
        $this->configure(['enabled' => 'yes', 'ticker' => 'trc20/usdt', 'payout_address' => self::TRON, 'callback_public_key' => 'LIVE']);
        self::assertSame(['trc20/usdt'], array_keys(Config::coins()));
        self::assertSame(self::TRON, Config::walletFor('trc20/usdt'));
        Config::upgrade();
        self::assertSame(['enabled' => 'yes', 'wallet_tron' => self::TRON], $GLOBALS['suawave_test_options'][Config::OPTION]);
        self::assertSame(['trc20/usdt'], array_keys(Config::coins()));
    }

    public function testUpgradeKeepsTheLegacyExternalOriginForOldAttemptsOnly(): void
    {
        unset($GLOBALS['suawave_test_options'][Config::LEGACY_ORIGIN_OPTION]);
        self::assertSame('', Config::legacyOrigin());
        $this->configure(['payout_address' => self::TRON, 'external_origin' => ' https://public.example:8443/shop/ ']);
        self::assertSame('https://shop.example', Config::trustedOrigin());
        Config::upgrade();
        self::assertSame('https://public.example:8443', Config::legacyOrigin());
        self::assertArrayNotHasKey('external_origin', $GLOBALS['suawave_test_options'][Config::OPTION]);
        self::assertSame('https://shop.example', Config::trustedOrigin());
        unset($GLOBALS['suawave_test_options'][Config::LEGACY_ORIGIN_OPTION]);
        $this->configure(['payout_address' => self::TRON, 'external_origin' => 'not a url']);
        Config::upgrade();
        self::assertArrayNotHasKey(Config::LEGACY_ORIGIN_OPTION, $GLOBALS['suawave_test_options']);
        self::assertSame('', Config::originOf('ftp://x.example'));
    }

    public function testThreeDecimalCurrencyTotalIsConvertedWithAllItsDecimals(): void
    {
        $urls = [];
        $client = new GatewayClient('https://gw.example', function (string $url) use (&$urls): array {
            $urls[] = $url;
            return [200, '{"status":"success","value_coin":"32.900000"}'];
        });
        self::assertSame('32.900000', Config::amountFor($client, 'trc20/usdt', '10.123', 'KWD'));
        self::assertStringContainsString('value=10.123', $urls[0]);
        self::assertStringContainsString('from=kwd', $urls[0]);
    }

    public function testUsdStoresPayOneToOneAndOtherCurrenciesAreConverted(): void
    {
        $calls = [];
        $client = new GatewayClient('https://testapi.suawave.com', static function (string $url) use (&$calls): array {
            $calls[] = $url;
            return [200, '{"status":"success","value_coin":"21.361147"}'];
        });
        self::assertSame('20.00', Config::amountFor($client, 'trc20/usdt', '20.00', 'USD'));
        self::assertSame('20.00', Config::amountFor($client, 'bep20/usdc', '20.00', 'usd'));
        self::assertSame([], $calls);
        self::assertSame('21.361147', Config::amountFor($client, 'trc20/usdt', '20.00', 'EUR'));
        self::assertSame(['https://testapi.suawave.com/trc20/usdt/convert/?value=20.00&from=eur'], $calls);
    }
}
