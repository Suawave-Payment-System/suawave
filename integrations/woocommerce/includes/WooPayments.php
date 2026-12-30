<?php

declare(strict_types=1);

namespace Suawave;

if (!defined('ABSPATH')) {
    exit;
}

final class WooPayments
{
    public const RENEWED = 'renewed';
    public const ALREADY_PAID = 'paid';

    private \Closure $qrSource;

    public function __construct(private WooOrderStore $store, private OrderLock $lock, callable $qrSource)
    {
        $this->qrSource = \Closure::fromCallable($qrSource);
    }

    public static function live(): self
    {
        global $wpdb;
        return new self(
            new WooOrderStore(),
            new WpOrderLock($wpdb),
            static fn (string $ticker, string $address, string $amount): ?string => Config::client()->qrCode($ticker, $address, $amount)
        );
    }

    public function open(\WC_Order $order, GatewayClient $client, string $ticker, string $payoutAddress, string $amount, bool $testMode = false): string
    {
        $orderId = (string) $order->get_id();
        if ($order->is_paid()) {
            return self::ALREADY_PAID;
        }
        $attempt = Checkout::open(
            $client,
            $ticker,
            $payoutAddress,
            $amount,
            static fn (string $nonce): string => Config::callbackUrl('woo', $orderId, $nonce)
        );
        $attempt['test_mode'] = $testMode;
        $attempt['quote_total'] = WooOrderStore::fiatTotal($order);
        $attempt['quote_currency'] = strtoupper((string) $order->get_currency());
        $attempt['callback_origin'] = Config::trustedOrigin();
        $renewed = $this->lock->transactional(
            self::lockKey($orderId),
            fn (Totals $totals): array => $this->renewLocked($orderId, $attempt, $totals)
        );
        if ($renewed !== self::RENEWED) {
            return self::ALREADY_PAID;
        }
        if ($attempt['expires_at'] !== '') {
            wp_schedule_single_event((int) $attempt['expires_at'] + 1, WooOrderStore::EXPIRY_HOOK, [(int) $orderId]);
        }
        return self::RENEWED;
    }

    private function renewLocked(string $orderId, array $attempt, Totals $totals): array
    {
        if (!$this->store->renew($orderId, $attempt, $totals)) {
            return [self::ALREADY_PAID, $totals];
        }
        if ($this->store->settleFromCredit($orderId, $totals)) {
            return [self::ALREADY_PAID, $totals->paid()];
        }
        return [self::RENEWED, $totals];
    }

    public function closeIfExpired(string $orderId, int $now): bool
    {
        if (!$this->store->isCloseDue($orderId, $now)) {
            return false;
        }
        return (bool) $this->lock->transactional(
            self::lockKey($orderId),
            fn (Totals $totals): array => [$this->store->closeExpired($orderId, $now, $totals), $totals]
        );
    }

    public function closeFromSchedule($orderId): void
    {
        try {
            $now = time();
            $this->closeIfExpired((string) $orderId, $now);
            $order = $this->store->find((string) $orderId);
            if ($order !== null && !$order->is_paid() && WooOrderStore::confirmingTicker($order, $now) !== '') {
                $expiresAt = PaymentWindow::fromMeta($order->get_meta('_suawave_expires_at'));
                if ($expiresAt !== null && !PaymentWindow::confirmationLapsed($expiresAt, $now)) {
                    wp_schedule_single_event($expiresAt + PaymentWindow::CONFIRMATION_GRACE, WooOrderStore::EXPIRY_HOOK, [(int) $orderId]);
                }
            }
        } catch (LockUnavailable) {
            wp_schedule_single_event(time() + 300, WooOrderStore::EXPIRY_HOOK, [(int) $orderId]);
        }
    }

    public function html(\WC_Order $order, bool $withQr, int $now, \DateTimeZone $zone, bool $forEmail = false, bool $watch = false): string
    {
        [$meta, $paid] = $this->current($order, $now);
        $qr = $withQr ? fn (): ?string => $this->qrImage($order, $meta) : null;
        $html = InstructionsView::html($meta, $paid, $now, $zone, (string) $order->get_order_number(), $qr, $forEmail);
        if ($watch && !$paid && !InstructionsView::isClosed($meta, $now) && $html !== '') {
            return PaymentStatus::watch($html, 'woo', (string) $order->get_id(), (string) $order->get_order_key(), self::revision($meta, $paid, $now));
        }
        return $html;
    }

    public function text(\WC_Order $order, int $now, \DateTimeZone $zone): string
    {
        [$meta, $paid] = $this->current($order, $now);
        return InstructionsView::text($meta, $paid, $now, $zone, (string) $order->get_order_number());
    }

    private function current(\WC_Order $order, int $now): array
    {
        $orderId = (string) $order->get_id();
        try {
            $this->closeIfExpired($orderId, $now);
        } catch (LockUnavailable) {
        }
        $fresh = $this->store->find($orderId) ?? $order;
        return [self::instructionMeta($fresh, $now), $fresh->is_paid()];
    }

    public static function instructionMeta(\WC_Order $order, int $now): array
    {
        $meta = ['confirming_ticker' => WooOrderStore::confirmingTicker($order, $now)];
        foreach (['address', 'amount', 'ticker', 'minimum', 'received', 'expires_at'] as $field) {
            $meta[$field] = (string) $order->get_meta('_suawave_' . $field);
        }
        return $meta;
    }

    public static function revision(array $meta, bool $paid, int $now): string
    {
        $closed = InstructionsView::isClosed($meta, $now);
        return PaymentStatus::revision([$meta, $paid, $closed]);
    }

    private function qrImage(\WC_Order $order, array $meta): ?string
    {
        $fresh = $this->store->find((string) $order->get_id()) ?? $order;
        $cached = (string) $fresh->get_meta('_suawave_qr');
        if ($cached !== '' && !Money::isPositive((string) ($meta['received'] ?? ''))) {
            return $cached;
        }
        $image = ($this->qrSource)($meta['ticker'], $meta['address'], InstructionsView::shownAmount($meta));
        if ($image !== null && !Money::isPositive((string) ($meta['received'] ?? ''))) {
            $fresh->update_meta_data('_suawave_qr', $image);
            $fresh->save();
        }
        return $image;
    }

    private static function lockKey(string $orderId): string
    {
        return CallbackProcessor::lockKey(['src' => 'woo'], $orderId);
    }
}
