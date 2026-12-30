<?php

declare(strict_types=1);

namespace Suawave\Payment\Core;

class CallbackProcessor
{
    private const TEST_LIVEMODE = '0';

    public function __construct(
        private readonly SignatureVerifier $verifier,
        private readonly PublicKeyProviderInterface $keys,
        private readonly PaymentLedgerInterface $ledger,
        private readonly ProcessedEventStoreInterface $events,
        private readonly OrderTransactionInterface $transactions
    ) {
    }

    public function handle(CallbackRequest $request): CallbackResponse
    {
        $method = strtoupper($request->method);
        if ($method !== 'GET' && $method !== 'POST') {
            return CallbackResponse::rejected(405, 'method not allowed');
        }
        if ($request->signature === '') {
            return CallbackResponse::rejected(401, 'missing signature');
        }
        $signedBytes = $method === 'GET' ? $request->fullUrl : $request->rawBody;
        try {
            if (!$this->signatureMatches($request->signature, $signedBytes)) {
                return CallbackResponse::rejected(401, 'invalid signature');
            }
        } catch (InvalidKeyException | GatewayException $exception) {
            return CallbackResponse::rejected(503, 'verification key unavailable');
        }

        $fields = $this->readFields($request, $method);
        if ($fields === null) {
            return CallbackResponse::rejected(400, 'malformed callback');
        }
        if ($this->isTestCallback($fields) !== $request->testMode) {
            return CallbackResponse::rejected(403, $request->testMode
                ? 'live callback refused while test mode is on'
                : 'test callback refused while test mode is off');
        }
        $uuid = $fields['uuid'] ?? '';
        $pending = $fields['pending'] ?? '';
        if ($uuid === '' || strlen($uuid) > 64 || ($pending !== '0' && $pending !== '1')) {
            return CallbackResponse::rejected(400, 'malformed callback');
        }
        return $this->handleDeposit($uuid, $fields, $pending === '1');
    }

    private function signatureMatches(string $signature, string $signedBytes): bool
    {
        $pinned = $this->keys->pinned();
        if ($pinned === '') {
            throw new InvalidKeyException('no verified callback public key is available');
        }
        if ($this->verifier->verify($pinned, $signature, $signedBytes)) {
            return true;
        }
        $candidate = $this->keys->candidate();
        if ($candidate !== ''
            && $candidate !== $pinned
            && $this->verifier->verify($candidate, $signature, $signedBytes)
        ) {
            $this->keys->promote($candidate);
            return true;
        }
        $fresh = $this->keys->refetch();
        if ($fresh === '' || $fresh === $pinned || $fresh === $candidate) {
            return false;
        }
        if ($this->verifier->verify($fresh, $signature, $signedBytes)) {
            $this->keys->promote($fresh);
            return true;
        }
        return false;
    }

    private function isTestCallback(array $fields): bool
    {
        return array_key_exists('livemode', $fields) && $fields['livemode'] === self::TEST_LIVEMODE;
    }

    private function handleDeposit(string $uuid, array $fields, bool $pending): CallbackResponse
    {
        $reference = $fields['order'] ?? '';
        $nonce = $fields['nonce'] ?? '';
        $address = $fields['address_in'] ?? '';
        $coin = $fields['coin'] ?? '';
        $amount = $fields['value_coin'] ?? '';
        $deposit = $fields['txid_in'] ?? '';
        $payout = is_string($fields['txid_out'] ?? null) ? $fields['txid_out'] : '';
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $reference) !== 1
            || $nonce === ''
            || $address === ''
            || $coin === ''
            || $deposit === ''
            || (!$pending && (!Decimal::isValid($amount) || !Decimal::isPositive($amount)))
        ) {
            return CallbackResponse::rejected(400, 'malformed callback');
        }

        return $this->transactions->runLocked(
            $reference,
            fn (): CallbackResponse => $this->applyDeposit(
                $reference,
                $nonce,
                $address,
                $coin,
                $uuid,
                $deposit,
                $amount,
                $pending,
                $payout
            )
        );
    }

    private function applyDeposit(
        string $reference,
        string $nonce,
        string $address,
        string $coin,
        string $uuid,
        string $deposit,
        string $amount,
        bool $pending,
        string $payout = ''
    ): CallbackResponse {
        $current = $this->ledger->find($reference);
        if ($current === null) {
            return CallbackResponse::rejected(404, 'unknown order');
        }
        $attempt = $this->matchingAttempt($current, $nonce, $address, $coin);
        if ($attempt === false) {
            return CallbackResponse::rejected(403, 'callback does not match the order');
        }
        if ($pending) {
            if (!$current->paid) {
                $ticker = $attempt === null ? $current->ticker : $current->previous[$attempt]['ticker'];
                $this->ledger->recordPending($reference, $nonce, $deposit, $ticker);
            }
            return CallbackResponse::acknowledged();
        }
        if (!$this->events->claim($uuid, $reference, $deposit)) {
            return CallbackResponse::acknowledged();
        }
        if ($current->paid) {
            $this->ledger->noteReconcile($reference, $uuid, $deposit, $amount);
            return CallbackResponse::acknowledged();
        }
        $received = $attempt === null ? $current->receivedAmount : $current->previous[$attempt]['received'];
        $expected = $attempt === null ? $current->expectedAmount : $current->previous[$attempt]['expected'];
        $total = Decimal::add($received, $amount);
        $quoteChanged = !$current->quoteMatchesOrder($attempt);
        $this->ledger->applyDeposit(
            $reference,
            $uuid,
            $deposit,
            $amount,
            $total,
            !$quoteChanged && Decimal::atLeast($total, $expected),
            $attempt,
            $quoteChanged,
            $payout
        );
        return CallbackResponse::acknowledged();
    }

    private function matchingAttempt(
        ExpectedPayment $current,
        string $nonce,
        string $address,
        string $coin
    ): int|false|null {
        if ($this->matches($current->nonce, $current->depositAddress, $current->ticker, $nonce, $address, $coin)) {
            return null;
        }
        foreach ($current->previous as $index => $attempt) {
            if ($this->matches($attempt['nonce'], $attempt['address'], $attempt['ticker'], $nonce, $address, $coin)) {
                return $index;
            }
        }
        return false;
    }

    private function matches(
        string $storedNonce,
        string $storedAddress,
        string $storedTicker,
        string $nonce,
        string $address,
        string $coin
    ): bool {
        return $storedNonce !== ''
            && hash_equals($storedNonce, $nonce)
            && $this->sameAddress($storedAddress, $address)
            && $coin === str_replace('/', '_', $storedTicker);
    }

    private function sameAddress(string $stored, string $received): bool
    {
        if (str_starts_with($stored, '0x') || str_starts_with($stored, '0X')) {
            return hash_equals(strtolower($stored), strtolower($received));
        }
        return hash_equals($stored, $received);
    }

    private function readFields(CallbackRequest $request, string $method): ?array
    {
        $query = [];
        $queryString = parse_url($request->fullUrl, PHP_URL_QUERY);
        if (is_string($queryString) && $queryString !== '') {
            parse_str($queryString, $query);
        }
        if ($method === 'GET') {
            return $this->onlyStrings($query);
        }
        $body = $this->readBody($request);
        if ($body === null) {
            return null;
        }
        unset($query['livemode']);
        $body = $this->onlyStrings($body);
        $query = $this->onlyStrings($query);
        if ($body === null || $query === null) {
            return null;
        }
        return $body + $query;
    }

    private function readBody(CallbackRequest $request): ?array
    {
        if (stripos($request->contentType, 'application/json') !== false) {
            $decoded = json_decode($request->rawBody, true);
            return is_array($decoded) ? $decoded : null;
        }
        $parsed = [];
        parse_str($request->rawBody, $parsed);
        return $parsed;
    }

    private function onlyStrings(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }
        foreach ($values as $value) {
            if (!is_string($value)) {
                return null;
            }
        }
        return $values;
    }
}
