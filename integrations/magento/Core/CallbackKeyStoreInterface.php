<?php

declare(strict_types=1);

namespace Suawave\Payment\Core;

interface CallbackKeyStoreInterface
{
    public function read(string $mode): array;

    public function claimRefresh(string $mode, int $now, int $cooldownSeconds): bool;

    public function saveCandidate(string $mode, string $pem): void;

    public function promote(string $mode, string $pem): void;
}
