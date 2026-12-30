<?php

declare(strict_types=1);

namespace Suawave;

final class PaymentRecord
{
    public const AWAITING = 'awaiting';
    public const DETECTED = 'detected';
    public const PAID = 'paid';
    public const EXPIRED = 'expired';
    public const SUPERSEDED = 'superseded';

    public function __construct(
        public readonly int $cartId,
        public readonly int $orderId,
        public readonly string $nonce,
        public readonly string $ticker,
        public readonly string $addressIn,
        public readonly string $payoutAddress,
        public readonly string $amount,
        public readonly string $minimum,
        public readonly string $received,
        public readonly string $status,
        public readonly ?int $expiresAt = null,
        public readonly string $quote = '',
        public readonly string $callbackOrigin = '',
        public readonly array $depositStates = []
    ) {
    }

    public function with(string $received, string $status, ?array $depositStates = null): self
    {
        return new self(
            $this->cartId,
            $this->orderId,
            $this->nonce,
            $this->ticker,
            $this->addressIn,
            $this->payoutAddress,
            $this->amount,
            $this->minimum,
            $received,
            $status,
            $this->expiresAt,
            $this->quote,
            $this->callbackOrigin,
            $depositStates ?? $this->depositStates
        );
    }

    public function withOrder(int $orderId): self
    {
        return new self(
            $this->cartId,
            $orderId,
            $this->nonce,
            $this->ticker,
            $this->addressIn,
            $this->payoutAddress,
            $this->amount,
            $this->minimum,
            $this->received,
            $this->status,
            $this->expiresAt,
            $this->quote,
            $this->callbackOrigin,
            $this->depositStates
        );
    }

    public function isConfirming(int $now): bool
    {
        return $this->status !== self::EXPIRED
            && !PaymentWindow::confirmationLapsed($this->expiresAt, $now)
            && $this->hasUnconfirmedTransfer();
    }

    public function hasUnconfirmedTransfer(): bool
    {
        if ($this->status === self::PAID) {
            return false;
        }
        return in_array(true, $this->depositStates, true)
            || ($this->status === self::DETECTED && $this->depositStates === [] && !Decimal::isPositive($this->received));
    }

    public function afterDetection(string $txid, int $now): self
    {
        if ($this->status === self::PAID || $this->status === self::EXPIRED
            || ($this->status === self::AWAITING && PaymentWindow::isClosed($this->expiresAt, $now))
            || PaymentWindow::confirmationLapsed($this->expiresAt, $now)
            || array_key_exists($txid, $this->depositStates)
        ) {
            return $this;
        }
        $states = $this->depositStates;
        $states[$txid] = true;
        $status = $this->status === self::SUPERSEDED ? $this->status : self::DETECTED;
        return $this->with($this->received, $status, $states);
    }

    public function afterConfirmation(string $txid, string $received): self
    {
        $states = $this->depositStates;
        unset($states['']);
        $states[$txid] = false;
        $status = $this->status === self::DETECTED && !in_array(true, $states, true) ? self::AWAITING : $this->status;
        return $this->with($received, $status, $states);
    }

    public function revision(int $now): string
    {
        return hash('sha256', serialize([$this->nonce, $this->status, $this->isConfirming($now), $this->received, $this->isOpen($now)]));
    }

    public function isOpen(int $now): bool
    {
        return ($this->status === self::AWAITING || $this->status === self::DETECTED)
            && !PaymentWindow::isClosed($this->expiresAt, $now);
    }

    public function isOverdue(int $now): bool
    {
        return in_array($this->status, [self::AWAITING, self::DETECTED], true)
            && PaymentWindow::isClosed($this->expiresAt, $now) && !$this->isConfirming($now);
    }
}
