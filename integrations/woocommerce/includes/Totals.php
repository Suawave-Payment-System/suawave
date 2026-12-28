<?php

declare(strict_types=1);

namespace Suawave;

if (!defined('ABSPATH')) {
    exit;
}

final class Totals
{
    public function __construct(
        public readonly string $received,
        public readonly array $txids,
        public readonly bool $paid,
        public readonly array $byCoin = []
    ) {
    }

    public static function empty(): self
    {
        return new self('0', [], false);
    }

    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        if (!is_array($data) || !is_string($data['received'] ?? null) || !Money::isDecimal($data['received']) || !is_array($data['txids'] ?? null) || !is_bool($data['paid'] ?? null)) {
            throw new \RuntimeException('corrupt totals row');
        }
        $byCoin = $data['by_coin'] ?? [];
        if (!is_array($byCoin)) {
            throw new \RuntimeException('corrupt totals row');
        }
        foreach ($byCoin as $coin => $value) {
            if (!is_string($coin) || !is_string($value) || !Money::isDecimal($value)) {
                throw new \RuntimeException('corrupt totals row');
            }
        }
        return new self($data['received'], array_values($data['txids']), $data['paid'], $byCoin);
    }

    public function toJson(): string
    {
        $data = ['received' => $this->received, 'txids' => $this->txids, 'paid' => $this->paid];
        if ($this->byCoin !== []) {
            $data['by_coin'] = $this->byCoin;
        }
        return (string) json_encode($data);
    }

    public function withDeposit(string $coin, string $value, string $txid): self
    {
        $byCoin = $this->byCoin;
        $byCoin[$coin] = Money::add($byCoin[$coin] ?? '0', $value);
        return new self(Money::add($this->received, $value), [...$this->txids, $txid], $this->paid, $byCoin);
    }

    public function paid(): self
    {
        return new self($this->received, $this->txids, true, $this->byCoin);
    }

    public function credit(string $coin, bool $onlyCoin): string
    {
        $credit = $this->byCoin[$coin] ?? '0';
        if (!$onlyCoin) {
            return $credit;
        }
        $attributed = '0';
        foreach ($this->byCoin as $value) {
            $attributed = Money::add($attributed, $value);
        }
        if (Money::compare($this->received, $attributed) <= 0) {
            return $credit;
        }
        return Money::add($credit, Money::subtract($this->received, $attributed));
    }
}
