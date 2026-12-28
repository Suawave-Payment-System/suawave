<?php

declare(strict_types=1);

namespace Suawave;

final class Quote
{
    public readonly string $currency;

    public function __construct(public readonly string $total, string $currency)
    {
        if (!Decimal::isPositive($total)) {
            throw new GatewayException('the order total is not a positive decimal');
        }
        $currency = strtoupper(trim($currency));
        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new GatewayException('the order currency is not a three letter code');
        }
        $this->currency = $currency;
    }

    public static function fromLabel(string $label): ?self
    {
        $parts = explode(' ', trim($label));
        if (count($parts) !== 2) {
            return null;
        }
        try {
            return new self($parts[0], $parts[1]);
        } catch (GatewayException) {
            return null;
        }
    }

    public function label(): string
    {
        return $this->total . ' ' . $this->currency;
    }

    public function isUsd(): bool
    {
        return $this->currency === 'USD';
    }
}
