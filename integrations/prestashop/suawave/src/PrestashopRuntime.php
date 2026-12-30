<?php

declare(strict_types=1);

namespace Suawave;

use Configuration;
use Context;
use DateTimeZone;
use Exception;
use Shop;
use Tools;

final class PrestashopRuntime
{
    public const TITLE = 'SUAWAVE_TITLE';
    public const WALLET_TRON = 'SUAWAVE_WALLET_TRON';
    public const WALLET_BSC = 'SUAWAVE_WALLET_BSC';
    public const WALLET_ETH = 'SUAWAVE_WALLET_ETH';
    public const AWAITING_STATE = 'SUAWAVE_OS_AWAITING';
    public const SCHEMA = 'SUAWAVE_SCHEMA';
    public const TEST_MODE = 'SUAWAVE_TEST_MODE';
    public const LIVE_KEY = 'SUAWAVE_PUBKEY';
    public const TEST_KEY = 'SUAWAVE_TEST_PUBKEY';
    public const LIVE_KEY_CANDIDATE = 'SUAWAVE_PUBKEY_CANDIDATE';
    public const TEST_KEY_CANDIDATE = 'SUAWAVE_TEST_PUBKEY_CANDIDATE';
    public const LIVE_API_URL = 'https://api.suawave.com';
    public const TEST_API_URL = 'https://testapi.suawave.com';
    public const DEFAULT_TITLE = 'Pay with crypto';
    public const LEGACY = ['SUAWAVE_API_URL', 'SUAWAVE_TICKER', 'SUAWAVE_PAYOUT', 'SUAWAVE_CURRENCY', 'SUAWAVE_PUBKEY_CHECKED', 'SUAWAVE_TEST_PUBKEY_CHECKED'];
    public const LEGACY_ORIGIN = 'SUAWAVE_ORIGIN';

    public static function setting(string $name): string
    {
        $value = Configuration::get($name);
        return is_string($value) ? $value : '';
    }

    public static function title(): string
    {
        $title = trim(self::setting(self::TITLE));
        return $title !== '' ? $title : self::DEFAULT_TITLE;
    }

    public static function walletSetting(string $network): string
    {
        return 'SUAWAVE_' . strtoupper(Networks::fieldFor($network));
    }

    public static function wallets(): array
    {
        $wallets = [];
        foreach (array_keys(Networks::ALL) as $network) {
            $wallets[Networks::fieldFor($network)] = trim(self::setting(self::walletSetting($network)));
        }
        return $wallets;
    }

    public static function coins(): array
    {
        return Networks::coins(self::wallets());
    }

    public static function payouts(): array
    {
        $wallets = self::wallets();
        $payouts = [];
        foreach (array_keys(Networks::coins($wallets)) as $ticker) {
            $payouts[$ticker] = Networks::walletFor($wallets, $ticker);
        }
        return $payouts;
    }

    public static function migrateLegacy(): void
    {
        $db = new PrestashopConnection();
        $names = implode(', ', array_map(static fn (string $name): string => "'" . $db->escape($name) . "'", LegacyMigration::names()));
        $rows = $db->fetchRows('SELECT `name`, `value`, `id_shop_group`, `id_shop` FROM `' . _DB_PREFIX_ . 'configuration` WHERE `name` IN (' . $names . ')');
        foreach (LegacyMigration::writes($rows, Shop::isFeatureActive()) as [$name, $value, $group, $shop]) {
            if ($group === 0 && $shop === 0) {
                Configuration::updateGlobalValue($name, $value);
            } else {
                Configuration::updateValue($name, $value, false, $group, $shop);
            }
        }
        foreach (self::LEGACY as $name) {
            Configuration::deleteByName($name);
        }
    }

    public static function isConfigured(): bool
    {
        return self::coins() !== [];
    }

    public static function isTestMode(): bool
    {
        return (string) Configuration::get(self::TEST_MODE) === '1';
    }

    public static function apiBaseUrl(): string
    {
        return self::isTestMode() ? self::TEST_API_URL : self::LIVE_API_URL;
    }

    public static function keySetting(): string
    {
        return self::isTestMode() ? self::TEST_KEY : self::LIVE_KEY;
    }

    public static function client(): GatewayClient
    {
        return new GatewayClient(self::apiBaseUrl(), new CurlTransport());
    }

    public static function keys(): CallbackKeys
    {
        $pem = self::keySetting();
        $candidate = self::isTestMode() ? self::TEST_KEY_CANDIDATE : self::LIVE_KEY_CANDIDATE;
        $slot = new RefreshSlot(new PrestashopConnection(), _DB_PREFIX_);
        self::ensureSchema();
        return new CallbackKeys(
            self::client(),
            self::isTestMode(),
            static fn (): array => ['pem' => self::setting($pem), 'candidate' => self::setting($candidate)],
            static function (array $state) use ($pem, $candidate): void {
                Configuration::updateValue($pem, (string) ($state['pem'] ?? ''));
                Configuration::updateValue($candidate, (string) ($state['candidate'] ?? ''));
            },
            static fn (string $name, int $now, int $window): bool => $slot->claim($name, $now, $window),
            null,
            static fn (string $name): ?int => $slot->claimedAt($name)
        );
    }

    public static function store(): SqlPaymentStore
    {
        self::ensureSchema();
        return new SqlPaymentStore(new PrestashopConnection(), _DB_PREFIX_);
    }

    public static function schema(): Schema
    {
        return new Schema(new PrestashopConnection(), _DB_PREFIX_);
    }

    public static function ensureSchema(): void
    {
        if (Configuration::get(self::SCHEMA) === Schema::VERSION) {
            return;
        }
        self::schema()->upgrade();
        Configuration::updateValue(self::SCHEMA, Schema::VERSION);
    }

    public static function shopBaseUrl(): string
    {
        return Tools::getShopDomainSsl(true) . (defined('__PS_BASE_URI__') ? __PS_BASE_URI__ : '/');
    }

    public static function origin(): string
    {
        return ShopUrl::origin(self::shopBaseUrl());
    }

    public static function callbackBaseUrl(): string
    {
        return ShopUrl::base(self::shopBaseUrl()) . 'index.php?fc=module&module=suawave&controller=callback';
    }

    public static function zone(): DateTimeZone
    {
        $zone = (string) Configuration::get('PS_TIMEZONE');
        try {
            return new DateTimeZone($zone !== '' ? $zone : 'UTC');
        } catch (Exception) {
            return new DateTimeZone('UTC');
        }
    }

    public static function labels(): PaymentLabel
    {
        return new PaymentLabel(
            'Suawave',
            self::zone(),
            static fn (string $text): string => (string) Context::getContext()->getTranslator()->trans($text, [], 'Modules.Suawave.Shop')
        );
    }

    public static function checkout(): CheckoutService
    {
        return new CheckoutService(
            self::client(),
            self::store(),
            self::payouts(),
            self::callbackBaseUrl(),
            null,
            new PrestashopOrderGateway(),
            self::labels(),
            self::isTestMode()
        );
    }

    public static function expiry(string $noteText): ExpiryNotifier
    {
        return new ExpiryNotifier(self::store(), new PrestashopOrderGateway(), $noteText, self::labels());
    }

    public static function processor(): CallbackProcessor
    {
        return new CallbackProcessor(
            self::keys(),
            self::origin(),
            self::store(),
            new PrestashopOrderGateway(),
            new PrestashopFailureLog(),
            self::labels(),
            self::isTestMode(),
            ShopUrl::signedOrigin(self::setting(self::LEGACY_ORIGIN)),
            Context::getContext()->getTranslator()->trans('Suawave payment received, waiting for network confirmation.', [], 'Modules.Suawave.Admin')
        );
    }
}
