<?php

declare(strict_types=1);

namespace Suawave;

if (!defined('ABSPATH')) {
    exit;
}

final class PaymentStatus
{
    private const ACTION = 'suawave_payment_status';

    public static function register(): void
    {
        add_action('wp_ajax_' . self::ACTION, [self::class, 'respond']);
        add_action('wp_ajax_nopriv_' . self::ACTION, [self::class, 'respond']);
    }

    public static function watch(string $html, string $source, string $reference, string $secret, string $revision): string
    {
        wp_enqueue_script('suawave-payment-status', plugins_url('assets/payment-status.js', dirname(__DIR__) . '/suawave-payment.php'), [], '1.1.2', true);
        $url = add_query_arg([
            'action' => self::ACTION,
            'source' => $source,
            'reference' => $reference,
            'token' => self::token($source, $reference, $secret),
        ], admin_url('admin-ajax.php'));
        return '<section data-suawave-status="' . esc_url($url) . '" data-suawave-revision="' . esc_attr($revision) . '">' . $html . '</section>';
    }

    public static function revision(array $state): string
    {
        return hash('sha256', serialize($state));
    }

    public static function respond(): void
    {
        nocache_headers();
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only status poll for guest checkouts; the HMAC token bound to the order key authenticates it.
        $source = isset($_GET['source']) && is_string($_GET['source']) ? sanitize_key(wp_unslash($_GET['source'])) : '';
        $reference = isset($_GET['reference']) && is_string($_GET['reference']) ? sanitize_text_field(wp_unslash($_GET['reference'])) : '';
        $token = isset($_GET['token']) && is_string($_GET['token']) ? sanitize_text_field(wp_unslash($_GET['token'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $revision = self::lookup($source, $reference, $token);
        wp_send_json(['revision' => $revision], $revision === null ? 404 : 200);
    }

    public static function lookup(string $source, string $reference, string $token): ?string
    {
        if ($token === '') {
            return null;
        }
        if ($source === 'wp' && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $reference) === 1) {
            $invoice = WpInvoiceStore::read($reference);
            if ($invoice !== null && self::authorized($source, $reference, (string) $invoice['nonce'], $token)) {
                return Invoices::revision($invoice, time());
            }
        }
        if ($source === 'woo' && ctype_digit($reference) && function_exists('wc_get_order')) {
            $order = (new WooOrderStore())->fresh($reference);
            if ($order !== null && self::authorized($source, $reference, (string) $order->get_order_key(), $token)) {
                $now = time();
                return WooPayments::revision(WooPayments::instructionMeta($order, $now), $order->is_paid(), $now);
            }
        }
        return null;
    }

    private static function authorized(string $source, string $reference, string $secret, string $token): bool
    {
        return $secret !== '' && hash_equals(self::token($source, $reference, $secret), $token);
    }

    private static function token(string $source, string $reference, string $secret): string
    {
        return hash_hmac('sha256', $source . ':' . $reference . ':' . $secret, wp_salt('auth'));
    }
}
