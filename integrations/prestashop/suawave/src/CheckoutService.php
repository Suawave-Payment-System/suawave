<?php

declare(strict_types=1);

namespace Suawave;

final class CheckoutService
{
    public const TEST_ORDER_NOTE = 'Suawave test-mode order: the payment address was created on the test environment https://testapi.suawave.com (mock chains), no real funds are involved.';

    public function __construct(
        private readonly GatewayClient $client,
        private readonly PaymentStore $store,
        private readonly array $payouts,
        private readonly string $callbackBaseUrl,
        private $clock = null,
        private readonly ?OrderGateway $orders = null,
        private readonly ?PaymentLabel $labels = null,
        private readonly bool $testMode = false
    ) {
    }

    public function begin(int $cartId, string $ticker, Quote $quote): PaymentRecord
    {
        $payout = (string) ($this->payouts[$ticker] ?? '');
        if ($payout === '') {
            throw new CoinUnavailable('the coin ' . $ticker . ' is not available, its wallet is not set');
        }
        $current = $this->store->findByCartId($cartId);
        if ($current !== null && ($current->status === PaymentRecord::PAID || $this->reusable($current, $ticker, $quote))) {
            return $current;
        }
        $amount = $this->amountFor($ticker, $quote);
        $nonce = bin2hex(random_bytes(16));
        $callbackUrl = $this->callbackBaseUrl
            . (str_contains($this->callbackBaseUrl, '?') ? '&' : '?')
            . http_build_query(['cart' => (string) $cartId, 'nonce' => $nonce], '', '&', PHP_QUERY_RFC3986);
        $created = $this->client->createAddress($ticker, $payout, $callbackUrl);
        if (Decimal::compare($amount, $created->minimum) < 0) {
            throw new GatewayException('the order amount is below the minimum of ' . $created->minimum);
        }
        return $this->store->transactional(function () use ($cartId, $ticker, $quote, $amount, $nonce, $created): PaymentRecord {
            $rows = $this->store->lockCart($cartId);
            $active = CartAttempts::paid($rows) ?? CartAttempts::confirming($rows, $this->now());
            if ($active !== null) {
                return $active;
            }
            $latest = CartAttempts::current($rows);
            if ($latest !== null && $this->reusable($latest, $ticker, $quote)) {
                return $latest;
            }
            if ($latest !== null && $latest->status !== PaymentRecord::EXPIRED) {
                if ($latest->hasUnconfirmedTransfer() && $latest->isOverdue($this->now())) {
                    if ($latest->orderId > 0) {
                        $this->orders?->addNote($latest->orderId, ExpiryNotifier::UNCONFIRMED_NOTE);
                    }
                    $this->store->save($latest->with($latest->received, PaymentRecord::EXPIRED));
                } else {
                    $this->store->save($latest->with($latest->received, PaymentRecord::SUPERSEDED));
                }
            }
            $orderId = CartAttempts::orderId($rows);
            $record = new PaymentRecord(
                $cartId,
                $orderId,
                $nonce,
                $ticker,
                $created->addressIn,
                $created->addressOut,
                $amount,
                $created->minimum,
                '0',
                PaymentRecord::AWAITING,
                $created->expiresAt,
                $quote->label(),
                ShopUrl::signedOrigin($this->callbackBaseUrl)
            );
            $this->store->save($record);
            if ($orderId > 0 && $this->orders !== null && $this->labels !== null) {
                $this->orders->relabel($orderId, $this->labels->open($record->expiresAt));
            }
            return $record;
        });
    }

    public function resume(int $cartId, ?Quote $orderQuote = null): ?PaymentRecord
    {
        $current = $this->store->findByCartId($cartId);
        if ($current === null) {
            return null;
        }
        $quote = $orderQuote ?? Quote::fromLabel($current->quote) ?? new Quote($current->amount, 'USD');
        return $this->begin($cartId, $current->ticker, $quote);
    }

    public function amountFor(string $ticker, Quote $quote): string
    {
        if ($quote->isUsd()) {
            return $quote->total;
        }
        $converted = $this->client->convert($ticker, $quote->total, $quote->currency);
        return Decimal::display($converted, Decimal::displayPlaces($ticker));
    }

    public function attachOrder(PaymentRecord $record, int $orderId): PaymentRecord
    {
        return $this->store->transactional(function () use ($record, $orderId): PaymentRecord {
            $fresh = CartAttempts::byAddress($this->store->lockCart($record->cartId), $record->addressIn) ?? $record;
            $attached = $fresh->withOrder($orderId);
            $this->store->save($attached);
            if ($this->testMode && $this->orders !== null && $fresh->orderId !== $orderId) {
                $this->orders->addNote($orderId, self::TEST_ORDER_NOTE);
            }
            return $attached;
        });
    }

    private function reusable(PaymentRecord $record, string $ticker, Quote $quote): bool
    {
        if ($record->isConfirming($this->now())) {
            return true;
        }
        if (!$record->isOpen($this->now()) || $record->ticker !== $ticker) {
            return false;
        }
        return $record->quote !== '' ? $record->quote === $quote->label() : $record->amount === $quote->total;
    }

    private function now(): int
    {
        return $this->clock === null ? time() : (int) ($this->clock)();
    }
}
