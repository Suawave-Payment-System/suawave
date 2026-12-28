<?php

declare(strict_types=1);

namespace Suawave;

if (!defined('ABSPATH')) {
    exit;
}

final class Config
{
    public const OPTION = 'woocommerce_suawave_settings';
    public const LIVE_BASE_URL = 'https://api.suawave.com';
    public const TEST_BASE_URL = 'https://testapi.suawave.com';
    public const DEFAULT_TITLE = 'Pay with crypto';
    public const DEFAULT_DESCRIPTION = 'Pay with a stablecoin from any wallet or exchange. You get the deposit address and the exact amount after you place the order.';
    public const LEGACY_TITLE = 'Pay with Suawave (USDT)';
    public const LEGACY_ORIGIN_OPTION = 'suawave_legacy_external_origin';
    public const LEGACY_KEYS = ['api_base_url', 'ticker', 'payout_address', 'callback_public_key', 'test_callback_public_key', 'external_origin', 'price_mode'];

    public static function all(): array
    {
        $stored = get_option(self::OPTION, []);
        return self::migrate(is_array($stored) ? $stored : []);
    }

    public static function get(string $name, string $default = ''): string
    {
        $value = self::all()[$name] ?? $default;
        return is_string($value) ? $value : $default;
    }

    public static function needsMigration(array $stored): bool
    {
        return array_intersect(self::LEGACY_KEYS, array_keys($stored)) !== [];
    }

    public static function migrate(array $stored): array
    {
        if (!self::needsMigration($stored)) {
            return $stored;
        }
        $address = trim(is_string($stored['payout_address'] ?? null) ? $stored['payout_address'] : '');
        $ticker = strtolower(trim(is_string($stored['ticker'] ?? null) ? $stored['ticker'] : ''));
        $network = Networks::forTicker($ticker === '' ? 'trc20/usdt' : $ticker);
        if ($address !== '' && $network !== null) {
            $field = Networks::fieldFor($network);
            if (trim(is_string($stored[$field] ?? null) ? $stored[$field] : '') === '') {
                $stored[$field] = $address;
            }
        }
        if (($stored['title'] ?? null) === self::LEGACY_TITLE) {
            $stored['title'] = self::DEFAULT_TITLE;
        }
        foreach (self::LEGACY_KEYS as $legacy) {
            unset($stored[$legacy]);
        }
        return $stored;
    }

    public static function upgrade(): void
    {
        $stored = get_option(self::OPTION, []);
        if (is_array($stored) && self::needsMigration($stored)) {
            $origin = self::originOf(is_string($stored['external_origin'] ?? null) ? $stored['external_origin'] : '');
            if ($origin !== '') {
                update_option(self::LEGACY_ORIGIN_OPTION, $origin, false);
            }
            update_option(self::OPTION, self::migrate($stored));
        }
    }

    public static function legacyOrigin(): string
    {
        $stored = get_option(self::LEGACY_ORIGIN_OPTION, '');
        return is_string($stored) ? self::originOf($stored) : '';
    }

    public static function originOf(string $url): string
    {
        $parts = wp_parse_url(trim($url));
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            return '';
        }
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    public static function testMode(): bool
    {
        return self::get('test_mode', 'no') === 'yes';
    }

    public static function baseUrl(): string
    {
        return self::testMode() ? self::TEST_BASE_URL : self::LIVE_BASE_URL;
    }

    public static function coins(): array
    {
        return Networks::coins(self::all());
    }

    public static function invalidWallets(): array
    {
        $settings = self::all();
        $invalid = [];
        foreach (Networks::ALL as $network => $spec) {
            $address = trim(is_string($settings[$spec['field']] ?? null) ? $settings[$spec['field']] : '');
            if ($address !== '' && !Networks::isValidAddress($network, $address)) {
                $invalid[] = $network;
            }
        }
        return $invalid;
    }

    public static function walletFor(string $ticker): string
    {
        return Networks::walletFor(self::all(), $ticker);
    }

    public static function trustedOrigin(): string
    {
        $parts = wp_parse_url(home_url('/'));
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
        if (isset($parts['port'])) {
            $origin .= ':' . $parts['port'];
        }
        return $origin;
    }

    public static function transport(): \Closure
    {
        return static function (string $url): array {
            $response = wp_safe_remote_get($url, ['timeout' => 15, 'redirection' => 0, 'headers' => ['Accept' => 'application/json']]);
            if (is_wp_error($response)) {
                throw new GatewayException(esc_html($response->get_error_message()));
            }
            return [(int) wp_remote_retrieve_response_code($response), (string) wp_remote_retrieve_body($response)];
        };
    }

    public static function client(): GatewayClient
    {
        return new GatewayClient(self::baseUrl(), self::transport());
    }

    public static function keys(): CallbackKeys
    {
        global $wpdb;
        $slot = new WpRefreshSlot($wpdb);
        return new CallbackKeys(
            self::baseUrl(),
            self::testMode(),
            self::transport(),
            static fn (string $name): mixed => get_option($name, []),
            static fn (string $name, array $value): bool => update_option($name, $value, false),
            static fn (string $name, int $now, int $window): bool => $slot->claim($name, $now, $window),
            null,
            static fn (string $name): ?int => $slot->claimedAt($name)
        );
    }

    public static function amountFor(GatewayClient $client, string $ticker, string $orderTotal, string $currency): string
    {
        if (!Money::isPositive($orderTotal)) {
            throw new GatewayException('The order total is not a positive decimal amount.');
        }
        if (strtoupper($currency) === 'USD') {
            return $orderTotal;
        }
        return $client->convert($ticker, $orderTotal, $currency);
    }

    public static function callbackUrl(string $source, string $orderId, string $nonce): string
    {
        $base = home_url('/');
        $separator = strpos($base, '?') === false ? '?' : '&';
        return $base . $separator . http_build_query([
            'suawave_callback' => '1',
            'src' => $source,
            'order' => $orderId,
            'nonce' => $nonce,
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
