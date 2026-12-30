<?php

declare(strict_types=1);

namespace Suawave;

if (!defined('ABSPATH')) {
    exit;
}

final class AdminOrderBox
{
    public const ID = 'suawave-payment';
    public const FIELDS = ['address', 'amount', 'ticker', 'minimum', 'received', 'expires_at'];

    public static function register(): void
    {
        add_action('add_meta_boxes', [self::class, 'add'], 10, 2);
    }

    public static function add($screen = '', $object = null): void
    {
        if (!function_exists('wc_get_order')) {
            return;
        }
        $order = self::orderFrom($object);
        if (!$order instanceof \WC_Order || $order->get_payment_method() !== WooOrderStore::GATEWAY_ID) {
            return;
        }
        add_meta_box(self::ID, __('Suawave payment', 'suawave-payments'), [self::class, 'render'], is_string($screen) && $screen !== '' ? $screen : null, 'side', 'high');
    }

    public static function render($object): void
    {
        $order = self::orderFrom($object);
        if (!$order instanceof \WC_Order) {
            return;
        }
        $now = time();
        if (!$order->is_paid()
            && PaymentWindow::confirmationLapsed(PaymentWindow::fromMeta($order->get_meta('_suawave_expires_at')), $now)
            && WooOrderStore::confirmingTicker($order, $now) !== ''
        ) {
            try {
                WooPayments::live()->closeIfExpired((string) $order->get_id(), $now);
                $order = wc_get_order($order->get_id()) ?: $order;
            } catch (LockUnavailable) {
            }
        }
        $meta = [];
        foreach (self::FIELDS as $field) {
            $meta[$field] = (string) $order->get_meta('_suawave_' . $field);
        }
        $html = self::html($meta, $order->is_paid(), $order->get_meta(WooOrderStore::TEST_MODE) === 'yes', $now, wp_timezone());
        echo wp_kses($html, ['p' => [], 'strong' => [], 'br' => [], 'wbr' => []]);
    }

    public static function html(array $meta, bool $paid, bool $testMode, int $now, \DateTimeZone $zone): string
    {
        $address = (string) ($meta['address'] ?? '');
        if ($address === '') {
            return '<p>' . esc_html(__('No deposit address was created for this order yet.', 'suawave-payments')) . '</p>';
        }
        $ticker = (string) ($meta['ticker'] ?? '');
        $symbol = Networks::symbol($ticker);
        $expiresAt = PaymentWindow::fromMeta($meta['expires_at'] ?? null);
        $received = (string) ($meta['received'] ?? '');
        if ($paid) {
            $status = __('Paid', 'suawave-payments');
        } elseif (PaymentWindow::isClosed($expiresAt, $now)) {
            $status = __('Payment window closed', 'suawave-payments');
        } else {
            $status = __('Waiting for payment', 'suawave-payments');
        }
        $rows = [[__('Status', 'suawave-payments'), $status]];
        $rows[] = [__('Coin', 'suawave-payments'), Networks::coinLabel($ticker)];
        $amount = (string) ($meta['amount'] ?? '');
        if (!$paid) {
            $due = InstructionsView::shownAmount($meta);
            if ($due !== '') {
                $rows[] = [__('Amount to pay', 'suawave-payments'), $due . ' ' . $symbol];
            }
        } elseif (Money::isDecimal($amount)) {
            $rows[] = [__('Order amount', 'suawave-payments'), Money::display($amount, Money::displayPlaces($ticker)) . ' ' . $symbol];
        }
        if (Money::isPositive($received)) {
            $rows[] = [__('Received so far', 'suawave-payments'), Money::plain($received) . ' ' . $symbol];
        }
        $rows[] = [__('Deposit address', 'suawave-payments'), $address];
        if ($expiresAt !== null && !$paid) {
            $rows[] = [__('Pay before', 'suawave-payments'), PaymentWindow::format($expiresAt, $zone)];
        }
        if ($testMode) {
            $rows[] = [__('Mode', 'suawave-payments'), __('Test mode, no real funds', 'suawave-payments')];
        }
        $html = '';
        foreach ($rows as [$label, $value]) {
            $shown = strpos($value, ' ') === false ? implode('<wbr>', array_map('esc_html', str_split($value, 8))) : esc_html($value);
            $html .= '<p><strong>' . esc_html($label) . '</strong><br>' . $shown . '</p>';
        }
        return $html;
    }

    private static function orderFrom($object): ?\WC_Order
    {
        if ($object instanceof \WC_Order) {
            return $object;
        }
        if (is_object($object) && isset($object->ID)) {
            $order = wc_get_order((int) $object->ID);
            return $order instanceof \WC_Order ? $order : null;
        }
        return null;
    }
}
