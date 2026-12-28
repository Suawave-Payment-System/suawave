<?php

declare(strict_types=1);

namespace Suawave;

if (!defined('ABSPATH')) {
    exit;
}

final class CallbackEndpoint
{
    public const HOOK_PRIORITY = 20;

    public static function register(): void
    {
        add_action('init', [self::class, 'maybeHandle'], self::HOOK_PRIORITY);
    }

    public static function maybeHandle(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Server-to-server callbacks have no WordPress nonce; the RSA signature authenticates the request.
        if (!isset($_GET['suawave_callback'])) {
            return;
        }
        $request = self::requestArguments((string) file_get_contents('php://input'));
        $query = CallbackParser::parseQuery($request[1]) ?? [];
        global $wpdb;
        $store = CallbackProcessor::sourceOf($query) === 'wp' ? new WpInvoiceStore() : new WooOrderStore();
        $keys = Config::keys();
        $handler = new CallbackHandler(
            $keys->ensure(),
            Config::trustedOrigin(),
            new CallbackProcessor($store, new WpLedger($wpdb), new WpOrderLock($wpdb)),
            Config::testMode(),
            $keys,
            static fn (array $query): array => is_string($query['order'] ?? null) && is_string($query['nonce'] ?? null) ? $store->callbackOrigins($query['order'], $query['nonce']) : []
        );
        $result = $handler->handle(...$request);
        status_header($result->status);
        nocache_headers();
        header('Content-Type: text/plain; charset=utf-8');
        echo esc_html($result->body);
        exit;
    }

    public static function requestArguments(string $rawBody): array
    {
        return [
            sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')),
            esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? '')),
            $rawBody,
            sanitize_text_field(wp_unslash($_SERVER['CONTENT_TYPE'] ?? '')),
            sanitize_text_field(wp_unslash($_SERVER['HTTP_X_CA_SIGNATURE'] ?? '')),
        ];
    }
}
