<?php

declare(strict_types=1);

namespace Suawave;

if (!defined('ABSPATH')) {
    exit;
}

final class OrderRecord
{
    public function __construct(
        public readonly string $nonce,
        public readonly string $addressIn,
        public readonly string $coin,
        public readonly string $amount,
        public readonly bool $current = true,
        public readonly string $quoteTotal = '',
        public readonly string $quoteCurrency = '',
        public readonly string $orderTotal = '',
        public readonly string $orderCurrency = '',
        private readonly ?OrderRecord $latestAttempt = null,
        private readonly ?bool $onlyCoin = null,
        private readonly bool $checksQuote = false
    ) {
    }

    public function withLatest(OrderRecord $latest, bool $onlyCoin): self
    {
        return new self($this->nonce, $this->addressIn, $this->coin, $this->amount, $this->current, $this->quoteTotal, $this->quoteCurrency, $this->orderTotal, $this->orderCurrency, $latest, $onlyCoin, true);
    }

    public function latest(): OrderRecord
    {
        return $this->latestAttempt ?? $this;
    }

    public function onlyCoin(): bool
    {
        return $this->onlyCoin ?? true;
    }

    public function checksQuote(): bool
    {
        return $this->checksQuote;
    }

    public function hasQuote(): bool
    {
        return $this->quoteTotal !== '' || $this->quoteCurrency !== '';
    }

    public function quoteMatchesOrder(): bool
    {
        if (!$this->hasQuote()) {
            return strtoupper($this->orderCurrency) === 'USD'
                && Money::isDecimal($this->amount)
                && Money::isDecimal($this->orderTotal)
                && Money::compare($this->amount, $this->orderTotal) === 0;
        }
        if (strtoupper($this->quoteCurrency) !== strtoupper($this->orderCurrency)) {
            return false;
        }
        if (!Money::isDecimal($this->quoteTotal) || !Money::isDecimal($this->orderTotal)) {
            return false;
        }
        return Money::compare($this->quoteTotal, $this->orderTotal) === 0;
    }

    public function payable(): bool
    {
        return !$this->checksQuote || $this->latest()->quoteMatchesOrder();
    }
}
