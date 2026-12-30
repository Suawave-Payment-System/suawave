<?php

declare(strict_types=1);

namespace Suawave;

if (!defined('ABSPATH')) {
    exit;
}

final class WooOrderStore implements OrderStore
{
    public const GATEWAY_ID = 'suawave';
    public const EXPIRY_HOOK = 'suawave_payment_expired';
    public const PREVIOUS_ATTEMPTS = '_suawave_previous_attempts';
    public const EXPIRY_NOTED = '_suawave_expiry_noted';
    private const CONFIRMATION_LAPSE_NOTED = '_suawave_confirmation_lapse_noted';
    public const DETECTED = '_suawave_detected';
    private const PENDING_DEPOSITS = '_suawave_pending_deposits';
    public const PAID_NONCE = '_suawave_paid_nonce';
    public const PAID_ADDRESS = '_suawave_paid_address';
    public const TEST_MODE = '_suawave_test_mode';
    public const TEST_MODE_NOTE = 'Suawave test-mode order: created on the Suawave test environment (mock chains). No real funds were or will be received for this payment.';

    private const ATTEMPT_FIELDS = ['nonce', 'address', 'coin', 'ticker', 'amount', 'minimum', 'expires_at', 'quote_total', 'quote_currency', 'callback_origin'];

    public function load(string $orderId, string $nonce): ?OrderRecord
    {
        $order = $this->fresh($orderId);
        if ($order === null || $nonce === '') {
            return null;
        }
        $attempts = self::attempts($order);
        foreach ($attempts as $attempt) {
            if (hash_equals($attempt->nonce, $nonce)) {
                return $attempt->withLatest(self::latestOf($attempts) ?? $attempt, self::onlyCoin($attempts));
            }
        }
        return null;
    }

    private static function latestOf(array $attempts): ?OrderRecord
    {
        foreach ($attempts as $attempt) {
            if ($attempt->current) {
                return $attempt;
            }
        }
        return null;
    }

    private static function onlyCoin(array $attempts): bool
    {
        return count(array_unique(array_map(static fn (OrderRecord $attempt): string => $attempt->coin, $attempts))) <= 1;
    }

    private static function attempts(\WC_Order $order): array
    {
        $orderTotal = self::fiatTotal($order);
        $orderCurrency = (string) $order->get_currency();
        $attempts = [];
        $current = (string) $order->get_meta('_suawave_nonce');
        if ($current !== '') {
            $attempts[] = new OrderRecord(
                $current,
                (string) $order->get_meta('_suawave_address'),
                (string) $order->get_meta('_suawave_coin'),
                (string) $order->get_meta('_suawave_amount'),
                true,
                (string) $order->get_meta('_suawave_quote_total'),
                (string) $order->get_meta('_suawave_quote_currency'),
                $orderTotal,
                $orderCurrency
            );
        }
        foreach (self::previousAttempts($order) as $attempt) {
            $attempts[] = new OrderRecord(
                (string) $attempt['nonce'],
                (string) ($attempt['address'] ?? ''),
                (string) ($attempt['coin'] ?? ''),
                (string) ($attempt['amount'] ?? ''),
                false,
                (string) ($attempt['quote_total'] ?? ''),
                (string) ($attempt['quote_currency'] ?? ''),
                $orderTotal,
                $orderCurrency
            );
        }
        return $attempts;
    }

    public function callbackOrigins(string $orderId, string $nonce): array
    {
        $order = $this->find($orderId);
        if ($order === null || $nonce === '') {
            return [];
        }
        $stored = null;
        $current = (string) $order->get_meta('_suawave_nonce');
        if ($current !== '' && hash_equals($current, $nonce)) {
            $stored = (string) $order->get_meta('_suawave_callback_origin');
        } else {
            foreach (self::previousAttempts($order) as $attempt) {
                if (hash_equals((string) $attempt['nonce'], $nonce)) {
                    $stored = (string) ($attempt['callback_origin'] ?? '');
                    break;
                }
            }
        }
        if ($stored === null) {
            return [];
        }
        if ($stored !== '') {
            return [$stored];
        }
        $legacy = Config::legacyOrigin();
        return $legacy === '' ? [] : [$legacy];
    }

    public static function fiatTotal(\WC_Order $order): string
    {
        $total = $order->get_total();
        if (is_string($total) && Money::isDecimal($total)) {
            return $total;
        }
        if (function_exists('wc_format_decimal') && function_exists('wc_get_price_decimals')) {
            return (string) wc_format_decimal($total, wc_get_price_decimals());
        }
        return is_scalar($total) ? (string) $total : '';
    }

    public function recordQuoteMismatch(string $orderId, OrderRecord $attempt, string $received): void
    {
        $order = $this->require($orderId);
        if (!$attempt->hasQuote()) {
            $order->add_order_note(sprintf(
                'Suawave did not mark this order paid: this payment was started before Suawave 1.1.1, so the order total cannot be checked against the quote it was made for. The order is now %s %s. Confirmed deposits total %s of the requested %s (%s attempt, address %s). Please check the order and the received amount, then complete it by hand, or set it to pending payment so the customer can pay again with a new quote for the current total.',
                self::exact($attempt->orderTotal),
                strtoupper($attempt->orderCurrency),
                Money::plain($received),
                self::exact($attempt->amount),
                $attempt->current ? 'current' : 'superseded',
                $attempt->addressIn
            ));
            $order->save();
            return;
        }
        $order->add_order_note(sprintf(
            'Suawave did not mark this order paid: the order total changed after the payment was quoted. The deposit was quoted for %s %s, the order is now %s %s. Confirmed deposits total %s of the quoted %s (%s attempt, address %s). Settle the difference with the customer, or set the order to pending payment so the customer can pay again with a new quote for the current total.',
            self::exact($attempt->quoteTotal),
            strtoupper($attempt->quoteCurrency),
            self::exact($attempt->orderTotal),
            strtoupper($attempt->orderCurrency),
            Money::plain($received),
            self::exact($attempt->amount),
            $attempt->current ? 'current' : 'superseded',
            $attempt->addressIn
        ));
        $order->save();
    }

    public function recordPending(string $orderId, string $txidIn, OrderRecord $attempt): void
    {
        $order = $this->require($orderId);
        $pending = self::pendingDeposits($order);
        if ($order->is_paid() || isset($pending[$txidIn])) {
            return;
        }
        $expiresAt = PaymentWindow::fromMeta($order->get_meta('_suawave_expires_at'));
        if (!$attempt->current) {
            $expiresAt = null;
            foreach (self::previousAttempts($order) as $previous) {
                if ($previous['nonce'] === $attempt->nonce) {
                    $expiresAt = PaymentWindow::fromMeta($previous['expires_at'] ?? null);
                    break;
                }
            }
        }
        $pending[$txidIn] = ['ticker' => str_replace('_', '/', $attempt->coin), 'nonce' => $attempt->nonce, 'expires_at' => $expiresAt];
        $order->update_meta_data(self::PENDING_DEPOSITS, $pending);
        $order->add_order_note(sprintf(
            /* translators: %s: Deposit transaction ID. */
            __('Deposit detected (%s). Payment received, awaiting network confirmation.', 'suawave-payments'),
            $txidIn
        ));
        $now = time();
        if (!PaymentWindow::confirmationLapsed($expiresAt, $now) && $order->has_status('pending')) {
            $order->update_status('on-hold');
        }
        $order->save();
        if ($expiresAt !== null) {
            wp_schedule_single_event(max($now + 1, $expiresAt + PaymentWindow::CONFIRMATION_GRACE), self::EXPIRY_HOOK, [(int) $orderId]);
        }
    }

    public static function confirmingTicker(\WC_Order $order, ?int $now = null): string
    {
        $nonce = (string) $order->get_meta('_suawave_nonce');
        foreach (self::pendingDeposits($order) as $deposit) {
            if (is_string($deposit)) {
                return $deposit;
            }
            if ($now === null || $deposit['nonce'] === $nonce || !PaymentWindow::confirmationLapsed($deposit['expires_at'], $now)) {
                return $deposit['ticker'];
            }
        }
        return $nonce !== '' && (string) $order->get_meta(self::DETECTED) === $nonce
            && !Money::isPositive((string) $order->get_meta('_suawave_received'))
            ? (string) $order->get_meta('_suawave_ticker')
            : '';
    }

    private static function pendingDeposits(\WC_Order $order): array
    {
        $pending = $order->get_meta(self::PENDING_DEPOSITS);
        return is_array($pending) ? $pending : [];
    }

    public function recordDeposit(string $orderId, OrderRecord $attempt, string $txidIn, string $txidOut, string $valueCoin, string $received, bool $paid): void
    {
        $order = $this->require($orderId);
        $pending = self::pendingDeposits($order);
        $wasConfirming = self::confirmingTicker($order) !== '';
        unset($pending[$txidIn]);
        $order->update_meta_data(self::PENDING_DEPOSITS, $paid ? [] : $pending);
        if ($attempt->current || $paid) {
            $order->delete_meta_data(self::DETECTED);
        }
        if ($wasConfirming && $pending === [] && !$paid
            && (string) $order->get_meta(self::CONFIRMATION_LAPSE_NOTED) !== (string) $order->get_meta('_suawave_nonce')
        ) {
            $order->delete_meta_data(self::EXPIRY_NOTED);
        }
        $order->update_meta_data('_suawave_received', $received);
        $order->add_order_note(self::depositNote(
            $attempt,
            $txidIn,
            $txidOut,
            Money::plain($valueCoin),
            Money::plain($received),
            self::exact((string) $order->get_meta('_suawave_amount'))
        ));
        if ($paid) {
            $order->update_meta_data(self::PAID_NONCE, $attempt->nonce);
            $order->update_meta_data(self::PAID_ADDRESS, $attempt->addressIn);
        }
        $order->save();
        if ($paid && !$order->is_paid() && $order->has_status(['pending', 'on-hold', 'failed', 'cancelled'])) {
            $order->payment_complete($txidIn);
        }
    }

    private static function depositNote(OrderRecord $attempt, string $txidIn, string $txidOut, string $value, string $received, string $amount): string
    {
        $note = sprintf(
            /* translators: 1: Deposit amount. 2: Deposit address. 3: Network name. 4: Payment attempt, current or superseded. 5: Deposit transaction ID. 6: Total amount received. 7: Amount due. */
            __('Confirmed deposit of %1$s to %2$s on %3$s (%4$s attempt, tx %5$s). Total received %6$s of %7$s.', 'suawave-payments'),
            $value,
            $attempt->addressIn,
            Networks::name(str_replace('_', '/', $attempt->coin)),
            $attempt->current ? 'current' : 'superseded',
            $txidIn,
            $received,
            $amount
        );
        $payout = $txidOut === ''
            ? __('Payout to your wallet follows.', 'suawave-payments')
            : sprintf(
                /* translators: %s: Payout transaction ID. */
                __('Paid out to your wallet (tx %s).', 'suawave-payments'),
                $txidOut
            );
        return $note . ' ' . $payout;
    }

    public function recordAfterPaid(string $orderId, string $addressIn, string $txidIn, string $valueCoin): void
    {
        $order = $this->require($orderId);
        $order->add_order_note(sprintf('Suawave payment received on a previous attempt, reconcile: confirmed deposit of %s to %s (inbound %s) after the order was already paid. The order status was not changed.', Money::plain($valueCoin), $addressIn, $txidIn));
        $order->save();
    }

    public function renew(string $orderId, array $attempt, Totals $totals): bool
    {
        $order = $this->require($orderId);
        if ($totals->paid || $order->is_paid()) {
            return false;
        }
        $previousNonce = (string) $order->get_meta('_suawave_nonce');
        $previousAddress = (string) $order->get_meta('_suawave_address');
        if ($previousNonce !== '') {
            $previous = [];
            foreach (self::ATTEMPT_FIELDS as $field) {
                $previous[$field] = (string) $order->get_meta('_suawave_' . $field);
            }
            $pending = self::pendingDeposits($order);
            foreach ($pending as $txid => $deposit) {
                if (is_string($deposit)) {
                    $pending[$txid] = [
                        'ticker' => $deposit,
                        'nonce' => $previousNonce,
                        'expires_at' => PaymentWindow::fromMeta($previous['expires_at']),
                    ];
                }
            }
            if ($pending !== []) {
                $order->update_meta_data(self::PENDING_DEPOSITS, $pending);
            }
            $order->update_meta_data(self::PREVIOUS_ATTEMPTS, [...self::previousAttempts($order), $previous]);
        }
        foreach (self::ATTEMPT_FIELDS as $field) {
            $order->update_meta_data('_suawave_' . $field, (string) ($attempt[$field] ?? ''));
        }
        $order->update_meta_data('_suawave_received', $totals->credit((string) ($attempt['coin'] ?? ''), self::onlyCoin(self::attempts($order))));
        $order->delete_meta_data('_suawave_qr');
        if (($attempt['test_mode'] ?? false) === true && $order->get_meta(self::TEST_MODE) !== 'yes') {
            $order->update_meta_data(self::TEST_MODE, 'yes');
            $order->add_order_note(self::TEST_MODE_NOTE);
        }
        $note = $previousNonce === ''
            ? 'Waiting for the crypto deposit.'
            : sprintf('New Suawave payment attempt with a new deposit address %s. The previous address %s is superseded; an on-time deposit to it still counts for this order until it is paid.', (string) $attempt['address'], $previousAddress);
        if ($order->has_status('on-hold')) {
            $order->add_order_note($note);
            $order->save();
        } else {
            $order->update_status('on-hold', $note);
        }
        return true;
    }

    public function settleFromCredit(string $orderId, Totals $totals): bool
    {
        $order = $this->require($orderId);
        if ($totals->paid || $order->is_paid()) {
            return false;
        }
        $attempts = self::attempts($order);
        $latest = self::latestOf($attempts);
        if ($latest === null || !Money::isDecimal($latest->amount)) {
            return false;
        }
        $credit = $totals->credit($latest->coin, self::onlyCoin($attempts));
        if (!Money::isPositive($credit) || Money::compare($credit, $latest->amount) < 0 || !$latest->quoteMatchesOrder()) {
            return false;
        }
        $order->update_meta_data(self::PAID_NONCE, $latest->nonce);
        $order->update_meta_data(self::PAID_ADDRESS, $latest->addressIn);
        $order->add_order_note(sprintf('The confirmed deposits already received in %s (%s) cover the new quote of %s for the current order total of %s %s, so the order is paid without a new deposit.', $latest->coin, Money::plain($credit), self::exact($latest->amount), self::exact($latest->orderTotal), strtoupper($latest->orderCurrency)));
        $order->save();
        $order->payment_complete();
        return true;
    }

    public function recordOtherCoin(string $orderId, OrderRecord $attempt, OrderRecord $latest, string $valueCoin): void
    {
        $order = $this->require($orderId);
        $order->add_order_note(sprintf(
            'Suawave did not count this deposit: %s in %s arrived on the %s attempt (address %s), but the order now waits for a payment in %s. Deposits in another coin never count towards the payment. Please check this deposit by hand and settle it with the customer.',
            Money::plain($valueCoin),
            $attempt->coin,
            $attempt->current ? 'current' : 'superseded',
            $attempt->addressIn,
            $latest->coin
        ));
        $order->save();
    }

    public function closeExpired(string $orderId, int $now, Totals $totals): bool
    {
        $order = $this->fresh($orderId);
        if ($order === null || $totals->paid || $order->is_paid()) {
            return false;
        }
        $nonce = (string) $order->get_meta('_suawave_nonce');
        $expiresAt = PaymentWindow::fromMeta($order->get_meta('_suawave_expires_at'));
        $confirming = self::confirmingTicker($order, $now) !== '';
        if (!self::closeDue($order, $nonce, $expiresAt, $confirming, $now)) {
            return false;
        }
        $order->update_meta_data(self::EXPIRY_NOTED, $nonce);
        $order->delete_meta_data('_suawave_qr');
        $closedOn = PaymentWindow::format((int) $expiresAt, wp_timezone());
        $lapsed = $confirming && PaymentWindow::confirmationLapsed($expiresAt, $now);
        if ($confirming && !$lapsed) {
            $order->add_order_note(sprintf(
                /* translators: %s: Payment window closing date and time. */
                __('The Suawave payment window closed on %s. A deposit was detected before it closed and is waiting for confirmation, so the order stays on hold. The deposit address is no longer shown to the customer.', 'suawave-payments'),
                $closedOn
            ));
            $order->save();
            return true;
        }
        if ($lapsed) {
            $order->update_meta_data(self::CONFIRMATION_LAPSE_NOTED, $nonce);
            $note = __('Suawave: transfer detected but never confirmed — check before shipping or cancelling.', 'suawave-payments');
        } else {
            $note = sprintf(
                /* translators: %s: Payment window closing date and time. */
                __('The Suawave payment window closed on %s without a confirmed payment. The deposit address is no longer shown to the customer; paying the order again issues a new address.', 'suawave-payments'),
                $closedOn
            );
        }
        if ($order->has_status('on-hold')) {
            $order->update_status('pending', $note);
        } else {
            $order->add_order_note($note);
            $order->save();
        }
        return true;
    }

    public function isCloseDue(string $orderId, int $now): bool
    {
        $order = $this->find($orderId);
        if ($order === null || $order->is_paid()) {
            return false;
        }
        return self::closeDue(
            $order,
            (string) $order->get_meta('_suawave_nonce'),
            PaymentWindow::fromMeta($order->get_meta('_suawave_expires_at')),
            self::confirmingTicker($order, $now) !== '',
            $now
        );
    }

    private static function closeDue(\WC_Order $order, string $nonce, ?int $expiresAt, bool $confirming, int $now): bool
    {
        if ($nonce === '' || !PaymentWindow::isClosed($expiresAt, $now)) {
            return false;
        }
        $key = $confirming && PaymentWindow::confirmationLapsed($expiresAt, $now)
            ? self::CONFIRMATION_LAPSE_NOTED
            : self::EXPIRY_NOTED;
        return (string) $order->get_meta($key) !== $nonce;
    }

    public function find(string $orderId): ?\WC_Order
    {
        if (preg_match('/^[0-9]{1,18}$/', $orderId) !== 1) {
            return null;
        }
        $order = wc_get_order((int) $orderId);
        if (!$order instanceof \WC_Order || $order->get_payment_method() !== self::GATEWAY_ID) {
            return null;
        }
        return $order;
    }

    public function fresh(string $orderId): ?\WC_Order
    {
        if (preg_match('/^[0-9]{1,18}$/', $orderId) !== 1) {
            return null;
        }
        $id = (int) $orderId;
        if (function_exists('clean_post_cache')) {
            clean_post_cache($id);
        }
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($id, 'orders');
            wp_cache_delete($id, 'post_meta');
        }
        self::clearWooCaches($id);
        $order = $this->find($orderId);
        $order?->read_meta_data(true);
        return $order;
    }

    private static function clearWooCaches(int $id): void
    {
        if (!function_exists('wc_get_container')) {
            return;
        }
        if (class_exists(\Automattic\WooCommerce\Caches\OrderCache::class)) {
            try {
                wc_get_container()->get(\Automattic\WooCommerce\Caches\OrderCache::class)->remove($id);
            } catch (\Throwable) {
            }
        }
        if (class_exists(\Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::class)) {
            try {
                $hpos = wc_get_container()->get(\Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::class);
                if (method_exists($hpos, 'clear_cached_data')) {
                    $hpos->clear_cached_data([$id]);
                }
            } catch (\Throwable) {
            }
        }
        if (class_exists(\Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStoreMeta::class)) {
            try {
                $meta = wc_get_container()->get(\Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStoreMeta::class);
                if (method_exists($meta, 'clear_cached_data')) {
                    $meta->clear_cached_data([$id]);
                }
            } catch (\Throwable) {
            }
        }
    }

    private function require(string $orderId): \WC_Order
    {
        $order = $this->fresh($orderId);
        if ($order === null) {
            throw new \RuntimeException('order vanished');
        }
        return $order;
    }

    private static function previousAttempts(\WC_Order $order): array
    {
        $stored = $order->get_meta(self::PREVIOUS_ATTEMPTS);
        if (!is_array($stored)) {
            return [];
        }
        return array_values(array_filter($stored, static fn (mixed $attempt): bool => is_array($attempt) && is_string($attempt['nonce'] ?? null) && $attempt['nonce'] !== ''));
    }

    private static function exact(string $value): string
    {
        return Money::isDecimal($value) ? Money::plain($value) : $value;
    }
}
