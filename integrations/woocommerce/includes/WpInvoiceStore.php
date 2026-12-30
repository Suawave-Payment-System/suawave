<?php

declare(strict_types=1);

namespace Suawave;

if (!defined('ABSPATH')) {
    exit;
}

final class WpInvoiceStore implements OrderStore
{
    private const PREFIX = 'suawave_invoice_';

    public static function create(string $reference, array $invoice): void
    {
        add_option(self::PREFIX . $reference, $invoice, '', 'no');
    }

    public static function read(string $reference): ?array
    {
        $invoice = get_option(self::PREFIX . $reference, null);
        return is_array($invoice) ? $invoice : null;
    }

    public function load(string $orderId, string $nonce): ?OrderRecord
    {
        $invoice = self::read($orderId);
        if ($invoice === null || !hash_equals((string) $invoice['nonce'], $nonce)) {
            return null;
        }
        return new OrderRecord(
            (string) $invoice['nonce'],
            (string) $invoice['address_in'],
            (string) $invoice['coin'],
            (string) $invoice['amount']
        );
    }

    public function callbackOrigins(string $orderId, string $nonce): array
    {
        $invoice = self::read($orderId);
        if ($invoice === null || $nonce === '' || !hash_equals((string) $invoice['nonce'], $nonce)) {
            return [];
        }
        $stored = (string) ($invoice['callback_origin'] ?? '');
        if ($stored !== '') {
            return [$stored];
        }
        $legacy = Config::legacyOrigin();
        return $legacy === '' ? [] : [$legacy];
    }

    public function recordPending(string $orderId, string $txidIn, OrderRecord $attempt): void
    {
        $invoice = self::read($orderId);
        if ($invoice === null) {
            throw new \RuntimeException('invoice vanished');
        }
        $pending = self::pendingDeposits($invoice);
        if (($invoice['paid'] ?? false) || in_array($txidIn, $pending, true)) {
            return;
        }
        $invoice['pending_deposits'] = [...$pending, $txidIn];
        $invoice['detected_txid'] = $txidIn;
        update_option(self::PREFIX . $orderId, $invoice, false);
        do_action('suawave_invoice_detected', $orderId, $invoice);
    }

    public static function pendingDeposits(array $invoice): array
    {
        if (isset($invoice['pending_deposits'])) {
            return $invoice['pending_deposits'];
        }
        return !empty($invoice['detected_txid']) && !Money::isPositive((string) $invoice['received'])
            ? [$invoice['detected_txid']]
            : [];
    }

    public function recordDeposit(string $orderId, OrderRecord $attempt, string $txidIn, string $txidOut, string $valueCoin, string $received, bool $paid): void
    {
        $invoice = self::read($orderId);
        if ($invoice === null) {
            throw new \RuntimeException('invoice vanished');
        }
        $invoice['pending_deposits'] = $paid ? [] : array_values(array_diff(self::pendingDeposits($invoice), [$txidIn]));
        $invoice['received'] = $received;
        $alreadyPaid = $invoice['paid'] === true;
        $invoice['paid'] = $alreadyPaid || $paid;
        update_option(self::PREFIX . $orderId, $invoice, false);
        if ($paid && !$alreadyPaid) {
            do_action('suawave_invoice_paid', $orderId, $invoice);
        }
    }

    public function recordOtherCoin(string $orderId, OrderRecord $attempt, OrderRecord $latest, string $valueCoin): void
    {
        $invoice = self::read($orderId);
        if ($invoice === null) {
            throw new \RuntimeException('invoice vanished');
        }
        $invoice['other_coin'] = [...($invoice['other_coin'] ?? []), ['coin' => $attempt->coin, 'value_coin' => $valueCoin]];
        update_option(self::PREFIX . $orderId, $invoice, false);
    }

    public function recordQuoteMismatch(string $orderId, OrderRecord $attempt, string $received): void
    {
        $invoice = self::read($orderId);
        if ($invoice === null) {
            throw new \RuntimeException('invoice vanished');
        }
        $invoice['quote_mismatch'] = true;
        update_option(self::PREFIX . $orderId, $invoice, false);
    }

    public function recordAfterPaid(string $orderId, string $addressIn, string $txidIn, string $valueCoin): void
    {
        $invoice = self::read($orderId);
        if ($invoice === null) {
            throw new \RuntimeException('invoice vanished');
        }
        $invoice['received_after_paid'] = [...($invoice['received_after_paid'] ?? []), ['txid_in' => $txidIn, 'value_coin' => $valueCoin]];
        update_option(self::PREFIX . $orderId, $invoice, false);
    }
}
