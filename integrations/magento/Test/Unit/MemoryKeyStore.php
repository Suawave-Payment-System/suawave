<?php

declare(strict_types=1);

namespace Suawave\Payment\Test\Unit;

use Suawave\Payment\Core\CallbackKeyStoreInterface;

final class MemoryKeyStore implements CallbackKeyStoreInterface
{
    public array $rows = [];
    public array $claims = [];

    public function read(string $mode): array
    {
        $row = $this->rows[$mode] ?? null;
        return $row === null ? [] : ['pinned' => $row['pinned'], 'candidate' => $row['candidate']];
    }

    public function claimRefresh(string $mode, int $now, int $cooldownSeconds): bool
    {
        $this->rows[$mode] ??= ['pinned' => '', 'candidate' => '', 'claimed' => 0];
        if ($this->rows[$mode]['claimed'] > $now - $cooldownSeconds) {
            $this->claims[] = [$mode, $now, false];
            return false;
        }
        $this->rows[$mode]['claimed'] = $now;
        $this->claims[] = [$mode, $now, true];
        return true;
    }

    public function saveCandidate(string $mode, string $pem): void
    {
        $this->rows[$mode]['candidate'] = $pem;
    }

    public function promote(string $mode, string $pem): void
    {
        $this->rows[$mode] ??= ['pinned' => '', 'candidate' => '', 'claimed' => 0];
        $this->rows[$mode]['pinned'] = $pem;
        $this->rows[$mode]['candidate'] = '';
    }
}
