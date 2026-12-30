<?php

declare(strict_types=1);

namespace Suawave;

if (!defined('ABSPATH')) {
    exit;
}

interface OrderStore
{
    public function load(string $orderId, string $nonce): ?OrderRecord;

    public function callbackOrigins(string $orderId, string $nonce): array;

    public function recordPending(string $orderId, string $txidIn, OrderRecord $attempt): void;

    public function recordDeposit(string $orderId, OrderRecord $attempt, string $txidIn, string $txidOut, string $valueCoin, string $received, bool $paid): void;

    public function recordOtherCoin(string $orderId, OrderRecord $attempt, OrderRecord $latest, string $valueCoin): void;

    public function recordQuoteMismatch(string $orderId, OrderRecord $attempt, string $received): void;

    public function recordAfterPaid(string $orderId, string $addressIn, string $txidIn, string $valueCoin): void;
}
