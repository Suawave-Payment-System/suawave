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

    public static function fromAmount(float $total, int $precision, string $currency): self
    {
        return new self(number_format($total, max(0, $precision), '.', ''), $currency);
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

    public function sameAs(self $other): bool
    {
        return $this->currency === $other->currency && Decimal::compare($this->total, $other->total) === 0;
    }

    public function matches(self $order): bool
    {
        return $this->currency === $order->currency
            && Decimal::compare($this->roundedTo($order->scale()), $order->total) === 0;
    }

    public function scale(): int
    {
        $position = strpos($this->total, '.');
        return $position === false ? 0 : strlen($this->total) - $position - 1;
    }

    public function roundedTo(int $places): string
    {
        $places = max(0, $places);
        if ($this->scale() <= $places) {
            return $this->total;
        }
        return bcadd($this->total, '0.' . str_repeat('0', $places) . '5', $places);
    }

    public function isUsd(): bool
    {
        return $this->currency === 'USD';
    }
}
