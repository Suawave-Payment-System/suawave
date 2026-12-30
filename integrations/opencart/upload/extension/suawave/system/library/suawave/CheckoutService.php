<?php

declare(strict_types=1);

namespace Suawave;

final class CheckoutService
{
    public function __construct(
        private readonly GatewayClient $client,
        private readonly PaymentStore $store,
        private readonly string $ticker,
        private readonly string $payoutAddress,
        private readonly string $callbackBaseUrl,
        private $clock = null,
        private readonly ?ExpiryNotifier $expiry = null
    ) {
    }

    public function begin(int $orderId, Quote $quote, ?callable $underLock = null): PaymentRecord
    {
        $existing = $this->store->findCurrentPayment($orderId, $this->now());
        $this->refuseAnotherCoin($existing);
        if (!$this->needsNewAttempt($existing, $quote)) {
            if ($underLock === null) {
                return $existing;
            }
            $kept = $this->store->withOrderLock($orderId, function () use ($orderId, $quote, $underLock): ?PaymentRecord {
                $current = $this->store->findCurrentPayment($orderId, $this->now());
                if ($this->needsNewAttempt($current, $quote)) {
                    return null;
                }
                $underLock($current, false);
                return $current;
            });
            if ($kept !== null) {
                return $kept;
            }
        }
        $nonce = bin2hex(random_bytes(16));
        $callbackUrl = $this->callbackBaseUrl
            . (str_contains($this->callbackBaseUrl, '?') ? '&' : '?')
            . http_build_query(['order' => (string) $orderId, 'nonce' => $nonce], '', '&', PHP_QUERY_RFC3986);
        $amount = $quote->isUsd() ? $quote->total : $this->client->convert($this->ticker, $quote->total, $quote->currency);
        $created = $this->client->createAddress($this->ticker, $this->payoutAddress, $callbackUrl);
        if (Decimal::compare($amount, $created->minimum) < 0) {
            throw new GatewayException('the order amount is below the minimum of ' . $created->minimum);
        }
        $record = new PaymentRecord(
            $orderId,
            $nonce,
            $this->ticker,
            $created->addressIn,
            $created->addressOut,
            $amount,
            $created->minimum,
            '0',
            PaymentRecord::AWAITING,
            $created->expiresAt,
            null,
            $quote->label(),
            ShopUrl::origin($this->callbackBaseUrl)
        );
        return $this->store->withOrderLock($orderId, function () use ($orderId, $quote, $record, $underLock): PaymentRecord {
            $current = $this->store->findCurrentPayment($orderId, $this->now());
            if (!$this->needsNewAttempt($current, $quote)) {
                if ($underLock !== null) {
                    $underLock($current, false);
                }
                return $current;
            }
            $this->refuseAnotherCoin($current);
            if ($current !== null) {
                $locked = $this->store->lockByAddressIn($current->addressIn);
                if ($locked !== null && $locked->status !== PaymentRecord::PAID) {
                    $now = $this->now();
                    if ($this->expiry !== null && $locked->hasUnconfirmedTransfer() && $locked->isOverdue($now)) {
                        $locked = $this->expiry->noteLocked($locked, $now);
                    }
                    $this->store->save($locked->with($locked->received, PaymentRecord::SUPERSEDED));
                }
            }
            $this->store->lockByAddressIn($record->addressIn);
            $this->store->save($record);
            if ($underLock !== null) {
                $underLock($record, $current !== null);
            }
            return $record;
        });
    }

    public static function quotes(PaymentRecord $record, Quote $quote): bool
    {
        if ($record->quote !== '') {
            $stored = Quote::fromLabel($record->quote);
            return $stored !== null && $stored->currency === $quote->currency && Decimal::compare($stored->total, $quote->total) === 0;
        }
        return $quote->isUsd() && $record->amount === $quote->total;
    }

    private function refuseAnotherCoin(?PaymentRecord $current): void
    {
        if ($current !== null && $current->status !== PaymentRecord::PAID && $current->ticker !== $this->ticker) {
            throw new GatewayException('order ' . $current->orderId . ' is paid in ' . $current->ticker . ', not ' . $this->ticker);
        }
    }

    private function needsNewAttempt(?PaymentRecord $current, Quote $quote): bool
    {
        if ($current === null) {
            return true;
        }
        if ($current->status === PaymentRecord::PAID || $current->isConfirming($this->now())) {
            return false;
        }
        if ($current->status === PaymentRecord::SUPERSEDED || !self::quotes($current, $quote) || $current->ticker !== $this->ticker) {
            return true;
        }
        return $current->isClosed($this->now());
    }

    private function now(): int
    {
        return $this->clock === null ? time() : (int) ($this->clock)();
    }
}
