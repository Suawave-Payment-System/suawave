<?php

declare(strict_types=1);

namespace Suawave\Payment\Core;

interface OrderTransactionInterface
{
    public function runLocked(string $orderReference, callable $work): mixed;
}
