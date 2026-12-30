<?php

declare(strict_types=1);

namespace Suawave;

use Throwable;

final class CallbackProcessor
{
    public const DETECTED_NOTE = 'Suawave payment received, waiting for network confirmation.';
    public const RECONCILE_NOTE = 'Suawave payment received on a previous attempt, reconcile';
    public const PAID_NOTE = 'Suawave payment received after the order was paid, reconcile';
    public const CHANGED_NOTE = 'Suawave payment received for a quote that no longer matches the order, the order was not marked paid, reconcile';
    public const UNCHECKED_NOTE = 'Suawave payment started before this version, the order total cannot be checked against its quote, the order was not marked paid, please check';

    public function __construct(
        private readonly PublicKeyProvider $keys,
        private readonly string $externalOrigin,
        private readonly PaymentStore $store,
        private readonly OrderGateway $orders,
        private readonly ?FailureLog $log = null,
        private readonly ?PaymentLabel $labels = null,
        private readonly bool $testMode = false,
        private readonly string $legacyOrigin = '',
        private readonly string $detectedNote = self::DETECTED_NOTE,
        private readonly ?\Closure $clock = null
    ) {
    }

    public function process(CallbackRequest $request): CallbackOutcome
    {
        try {
            $verdict = $this->verdict($request);
        } catch (InvalidPublicKey | GatewayException) {
            return CallbackOutcome::rejected(503, 'verification_key_unavailable');
        }
        if ($verdict !== Verdict::Valid) {
            return CallbackOutcome::rejected(401, $verdict->value);
        }
        $fields = $request->fields();
        if ($fields === null) {
            return CallbackOutcome::rejected(400, 'unreadable_fields');
        }
        $isTestCallback = ($fields['livemode'] ?? null) === '0';
        if ($isTestCallback && !$this->testMode) {
            return CallbackOutcome::rejected(400, 'test_callback_in_live_mode');
        }
        if (!$isTestCallback && $this->testMode) {
            return CallbackOutcome::rejected(400, 'live_callback_in_test_mode');
        }
        $event = self::readEvent($fields);
        if ($event === null) {
            return CallbackOutcome::rejected(400, 'malformed_event');
        }
        try {
            return $this->store->transactional(fn (): CallbackOutcome => $this->apply($request, $fields, $event));
        } catch (Throwable $failure) {
            $this->log?->record($failure);
            return CallbackOutcome::rejected(500, 'processing_failed');
        }
    }

    private function verdict(CallbackRequest $request): Verdict
    {
        $current = $this->keys->current();
        if ($current === '') {
            throw new GatewayException('no usable callback public key');
        }
        $messages = $this->messages($request, [$this->externalOrigin, $this->legacyOrigin]);
        $verifier = new SignatureVerifier($current);
        $verdict = self::verifyAny($verifier, $messages, $request->signatureHeader);
        if ($verdict === Verdict::InvalidSignature && $request->method !== 'POST') {
            $stored = array_values(array_diff($this->messages($request, [$this->storedOrigin($request)]), $messages));
            $messages = array_merge($messages, $stored);
            $verdict = self::verifyAny($verifier, $stored, $request->signatureHeader);
        }
        if ($verdict !== Verdict::InvalidSignature) {
            return $verdict;
        }
        $candidate = $this->keys->candidate();
        if ($candidate === '') {
            return $verdict;
        }
        $retried = self::verifyAny(new SignatureVerifier($candidate), $messages, $request->signatureHeader);
        if ($retried === Verdict::Valid) {
            $this->keys->pin($candidate);
        }
        return $retried === Verdict::Valid ? $retried : $verdict;
    }

    private function messages(CallbackRequest $request, array $origins): array
    {
        if ($request->method === 'POST') {
            return [$request->rawBody];
        }
        $messages = [];
        foreach ($origins as $origin) {
            if ($origin !== '') {
                $messages[] = $request->signedMessage($origin);
            }
        }
        return array_values(array_unique($messages));
    }

    private function storedOrigin(CallbackRequest $request): string
    {
        $address = ($request->fields() ?? [])['address_in'] ?? '';
        if ($address === '') {
            return '';
        }
        try {
            return $this->store->findByAddressIn($address)?->callbackOrigin ?? '';
        } catch (Throwable $failure) {
            $this->log?->record($failure);
            return '';
        }
    }

    private static function verifyAny(SignatureVerifier $verifier, array $messages, ?string $signatureHeader): Verdict
    {
        $verdict = Verdict::InvalidSignature;
        foreach ($messages as $message) {
            $verdict = $verifier->verify($message, $signatureHeader);
            if ($verdict !== Verdict::InvalidSignature) {
                return $verdict;
            }
        }
        return $verdict;
    }

    private function apply(CallbackRequest $request, array $fields, array $event): CallbackOutcome
    {
        $found = $this->store->findByAddressIn($event['address_in']);
        if ($found === null) {
            return CallbackOutcome::acknowledged('unknown_address');
        }
        $rows = $this->store->lockCart($found->cartId);
        $record = CartAttempts::byAddress($rows, $event['address_in']);
        if ($record === null) {
            return CallbackOutcome::acknowledged('unknown_address');
        }
        if (!self::matchesRecord($request, $fields, $event, $record)) {
            return CallbackOutcome::rejected(400, 'record_mismatch');
        }
        $orderId = CartAttempts::orderId($rows);
        if ($orderId === 0) {
            return $event['pending'] === '1'
                ? CallbackOutcome::acknowledged('pending')
                : CallbackOutcome::rejected(503, 'order_not_created');
        }
        if (!$this->store->claimEvent($event['uuid'], $record->addressIn)) {
            return CallbackOutcome::acknowledged('duplicate');
        }
        $isCurrent = CartAttempts::current($rows)?->addressIn === $record->addressIn;
        $paid = CartAttempts::paid($rows);
        if ($event['pending'] === '1') {
            if ($paid === null) {
                $detected = $record->afterDetection($event['deposit'], $this->clock === null ? time() : ($this->clock)());
                if ($detected !== $record) {
                    $this->store->save($detected);
                    $this->orders->addNote($orderId, $this->detectedNote);
                }
            }
            return CallbackOutcome::acknowledged('pending');
        }
        $received = Decimal::add($record->received, $event['value_coin']);
        $record = $record->afterConfirmation($event['deposit'], $received);
        if ($paid !== null) {
            $this->store->save($record);
            $note = $paid->addressIn === $record->addressIn ? self::PAID_NOTE : self::RECONCILE_NOTE;
            $this->orders->addNote($orderId, $note . ': ' . Decimal::plain($event['value_coin']) . ' ' . strtoupper($record->ticker) . ' to ' . $record->addressIn);
            return CallbackOutcome::acknowledged('already_paid');
        }
        if (Decimal::compare($received, $record->amount) < 0) {
            $this->store->save($record);
            $this->orders->addNote(
                $orderId,
                'Suawave partial deposit confirmed on ' . $record->addressIn . ': received ' . Decimal::plain($event['value_coin']) . ' ' . strtoupper($record->ticker)
                . ', total received ' . Decimal::plain($received) . ' of ' . Decimal::plain($record->amount) . ', outstanding ' . Decimal::plain(self::outstanding($record->amount, $received)) . $event['txid'] . '.'
            );
            return CallbackOutcome::acknowledged('underpaid');
        }
        $refusal = $this->totalRefusal($orderId, $record);
        if ($refusal !== null) {
            [$reason, $note] = $refusal;
            $this->store->save($record);
            $this->orders->addNote(
                $orderId,
                $note . ': received ' . Decimal::plain($received) . ' ' . strtoupper($record->ticker) . ' to ' . $record->addressIn
                . ($reason === 'order_changed' ? ' for the quote ' . $record->quote : ' for an amount of ' . Decimal::plain($record->amount))
                . ', the order total is now ' . $this->orderTotalLabel($orderId) . $event['txid'] . '.'
            );
            return CallbackOutcome::acknowledged($reason);
        }
        if ($this->labels !== null) {
            $this->orders->relabel($orderId, $this->labels->paid());
        }
        $this->orders->markPaid(
            $orderId,
            'Suawave payment confirmed on ' . Networks::name($record->ticker) . ', received ' . Decimal::plain($received) . ' of ' . Decimal::plain($record->amount) . ' to ' . $record->addressIn . $event['txid'] . '. ' . self::payoutNote($event)
        );
        $this->store->save($record->with($received, PaymentRecord::PAID));
        return CallbackOutcome::acknowledged($isCurrent ? 'paid' : 'paid_previous_attempt');
    }

    private function totalRefusal(int $orderId, PaymentRecord $record): ?array
    {
        $quoted = Quote::fromLabel($record->quote);
        $refusal = $quoted === null ? ['quote_missing', self::UNCHECKED_NOTE] : ['order_changed', self::CHANGED_NOTE];
        if ($quoted === null && Decimal::isPositive($record->amount)) {
            $quoted = new Quote($record->amount, 'USD');
        }
        $actual = $this->orders->orderQuote($orderId);
        if ($quoted === null || $actual === null) {
            return $refusal;
        }
        return $quoted->matches($actual) ? null : $refusal;
    }

    private function orderTotalLabel(int $orderId): string
    {
        return $this->orders->orderQuote($orderId)?->label() ?? 'unknown';
    }

    private static function readEvent(array $fields): ?array
    {
        foreach (['uuid', 'address_in', 'address_out', 'coin', 'pending'] as $name) {
            if (!isset($fields[$name]) || $fields[$name] === '') {
                return null;
            }
        }
        if (strlen($fields['uuid']) > 64) {
            return null;
        }
        if ($fields['pending'] !== '0' && $fields['pending'] !== '1') {
            return null;
        }
        $valueCoin = '0';
        if ($fields['pending'] === '0') {
            $valueCoin = $fields['value_coin'] ?? '';
            if (!Decimal::isPositive($valueCoin)) {
                return null;
            }
        }
        return [
            'uuid' => $fields['uuid'],
            'address_in' => $fields['address_in'],
            'address_out' => $fields['address_out'],
            'coin' => $fields['coin'],
            'pending' => $fields['pending'],
            'value_coin' => $valueCoin,
            'deposit' => $fields['txid_in'] ?? '',
            'txid' => self::isTxid($fields['txid_in'] ?? null) ? ', transaction ' . $fields['txid_in'] : '',
            'payout' => self::isTxid($fields['txid_out'] ?? null) ? $fields['txid_out'] : '',
        ];
    }

    private static function isTxid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9A-Za-z_:-]{1,128}$/D', $value) === 1;
    }

    private static function payoutNote(array $event): string
    {
        return $event['payout'] === ''
            ? 'Payout to your wallet follows.'
            : 'Paid out to your wallet, transaction ' . $event['payout'] . '.';
    }

    private static function outstanding(string $amount, string $received): string
    {
        $scale = 0;
        foreach ([$amount, $received] as $value) {
            $position = strpos($value, '.');
            $scale = max($scale, $position === false ? 0 : strlen($value) - $position - 1);
        }
        return bcsub($amount, $received, $scale);
    }

    private static function matchesRecord(CallbackRequest $request, array $fields, array $event, PaymentRecord $record): bool
    {
        if ($event['coin'] !== str_replace('/', '_', $record->ticker)) {
            return false;
        }
        if ($event['address_out'] !== $record->payoutAddress) {
            return false;
        }
        if ($request->method === 'GET') {
            return ($fields['cart'] ?? null) === (string) $record->cartId
                && hash_equals($record->nonce, $fields['nonce'] ?? '');
        }
        return true;
    }
}
