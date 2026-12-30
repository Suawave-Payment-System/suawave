<?php

declare(strict_types=1);

namespace Suawave\Payment\Core;

interface AttemptLedgerInterface extends PaymentLedgerInterface
{
    public function replaceAttempt(string $orderReference, array $opened): void;

    public function recordExpiry(string $orderReference, string $marker, string $note): void;
}
