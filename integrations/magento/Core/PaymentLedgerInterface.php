<?php

declare(strict_types=1);

namespace Suawave\Payment\Core;

interface PaymentLedgerInterface
{
    public function find(string $orderReference): ?ExpectedPayment;

    public function recordPending(string $orderReference, string $nonce, string $depositTransaction, string $ticker): void;

    public function applyDeposit(
        string $orderReference,
        string $eventUuid,
        string $depositTransaction,
        string $depositAmount,
        string $newReceivedTotal,
        bool $fullyPaid,
        ?int $previousAttempt = null,
        bool $quoteChanged = false,
        string $payoutTransaction = ''
    ): void;

    public function noteReconcile(
        string $orderReference,
        string $eventUuid,
        string $depositTransaction,
        string $depositAmount
    ): void;
}
