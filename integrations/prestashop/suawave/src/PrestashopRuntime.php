<?php

declare(strict_types=1);

namespace Suawave;

use Configuration;
use Context;
use DateTimeZone;
use Exception;

final class PrestashopRuntime
{
    public const API_URL = 'SUAWAVE_API_URL';
    public const TICKER = 'SUAWAVE_TICKER';
    public const PAYOUT = 'SUAWAVE_PAYOUT';
    public const ORIGIN = 'SUAWAVE_ORIGIN';
    public const CURRENCY = 'SUAWAVE_CURRENCY';
    public const AWAITING_STATE = 'SUAWAVE_OS_AWAITING';
    public const SCHEMA = 'SUAWAVE_SCHEMA';
    public const TEST_MODE = 'SUAWAVE_TEST_MODE';
    public const TEST_API_URL = 'https://testapi.suawave.com';

    public static function setting(string $name): string
    {
        $value = Configuration::get($name);
        return is_string($value) && $value !== '' ? $value : ($name === self::API_URL ? 'https://api.suawave.com' : '');
    }

    public static function isConfigured(): bool
    {
        foreach ([self::API_URL, self::TICKER, self::PAYOUT, self::ORIGIN, self::CURRENCY] as $name) {
            if (self::setting($name) === '') {
                return false;
            }
        }
        return true;
    }

    public static function isTestMode(): bool
    {
        return (string) Configuration::get(self::TEST_MODE) === '1';
    }

    public static function apiBaseUrl(): string
    {
        return self::isTestMode() ? self::TEST_API_URL : self::setting(self::API_URL);
    }

    public static function keySetting(): string
    {
        return self::isTestMode() ? PrestashopPublicKeyProvider::TEST_SETTING : PrestashopPublicKeyProvider::SETTING;
    }

    public static function client(): GatewayClient
    {
        return new GatewayClient(self::apiBaseUrl(), new CurlTransport());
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

    public static function callbackBaseUrl(): string
    {
        return rtrim(self::setting(self::ORIGIN), '/') . '/index.php?fc=module&module=suawave&controller=callback';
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
            self::setting(self::TICKER),
            self::setting(self::PAYOUT),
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
            new PrestashopPublicKeyProvider(self::client(), self::keySetting()),
            self::setting(self::ORIGIN),
            self::store(),
            new PrestashopOrderGateway(),
            new PrestashopFailureLog(),
            self::labels(),
            self::isTestMode()
        );
    }
}
