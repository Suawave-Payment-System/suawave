<?php

declare(strict_types=1);

namespace Suawave\Payment\Core;

class ExpectedPayment
{
    public const NONCE = 'suawave_nonce';
    public const ADDRESS = 'suawave_address';
    public const TICKER = 'suawave_ticker';
    public const EXPECTED = 'suawave_expected_amount';
    public const MINIMUM = 'suawave_minimum';
    public const RECEIVED = 'suawave_received_amount';
    public const PAID = 'suawave_paid';
    public const DEPOSIT_STATES = 'suawave_deposit_states';
    public const EXPIRES_AT = 'suawave_expires_at';
    public const EXPIRY_NOTED = 'suawave_expiry_noted';
    public const CONFIRMATION_LAPSE_SUFFIX = ':unconfirmed';
    public const PREVIOUS = 'suawave_previous_attempts';
    public const PAID_BY = 'suawave_paid_by';
    public const CALLBACK_URL = 'suawave_callback_url';
    public const FIAT_AMOUNT = 'suawave_fiat_amount';
    public const FIAT_CURRENCY = 'suawave_fiat_currency';

    public function __construct(
        public readonly string $orderReference,
        public readonly string $nonce,
        public readonly string $depositAddress,
        public readonly string $ticker,
        public readonly string $expectedAmount,
        public readonly string $receivedAmount,
        public readonly bool $paid,
        public readonly ?int $expiresAt = null,
        public readonly bool $expiryNoted = false,
        public readonly array $previous = [],
        public readonly ?string $minimum = null,
        public readonly string $callbackUrl = '',
        public readonly array $quote = [],
        public readonly array $orderTotal = [],
        public readonly ?int $storeId = null,
        public readonly string $confirmingTicker = '',
        public readonly array $previousConfirmations = []
    ) {
    }

    public static function fromInfo(
        string $orderReference,
        array $info,
        array $orderTotal = [],
        ?int $storeId = null
    ): ?self
    {
        foreach ([self::NONCE, self::ADDRESS, self::TICKER, self::EXPECTED, self::RECEIVED] as $field) {
            if (!isset($info[$field]) || !is_string($info[$field])) {
                return null;
            }
        }
        $previous = [];
        foreach (is_array($info[self::PREVIOUS] ?? null) ? $info[self::PREVIOUS] : [] as $attempt) {
            if (is_array($attempt)
                && is_string($attempt['nonce'] ?? null)
                && is_string($attempt['address'] ?? null)
                && is_string($attempt['ticker'] ?? null)
                && is_string($attempt['expected'] ?? null)
                && is_string($attempt['received'] ?? null)
                && Decimal::isValid($attempt['expected'])
                && Decimal::isValid($attempt['received'])
            ) {
                $previous[] = $attempt;
            }
        }
        return new self(
            $orderReference,
            $info[self::NONCE],
            $info[self::ADDRESS],
            $info[self::TICKER],
            $info[self::EXPECTED],
            $info[self::RECEIVED],
            ($info[self::PAID] ?? '0') === '1',
            PaymentWindow::fromStored($info[self::EXPIRES_AT] ?? null),
            in_array($info[self::EXPIRY_NOTED] ?? '', [$info[self::NONCE], $info[self::NONCE] . self::CONFIRMATION_LAPSE_SUFFIX], true),
            $previous,
            self::validMinimum($info),
            is_string($info[self::CALLBACK_URL] ?? null) ? $info[self::CALLBACK_URL] : '',
            self::quoteOf((string) ($info[self::FIAT_AMOUNT] ?? ''), (string) ($info[self::FIAT_CURRENCY] ?? '')),
            self::quoteOf((string) ($orderTotal['amount'] ?? ''), (string) ($orderTotal['currency'] ?? '')),
            $storeId,
            self::firstPendingTicker((array) ($info[self::DEPOSIT_STATES][$info[self::NONCE]] ?? [])),
            self::previousConfirmations($info, $previous)
        );
    }

    public function confirmingTickerAt(int $now): string
    {
        if ($this->confirmingTicker !== '' && !PaymentWindow::confirmationLapsed($this->expiresAt, $now)) {
            return $this->confirmingTicker;
        }
        foreach ($this->previousConfirmations as [$ticker, $expiresAt]) {
            if (!PaymentWindow::confirmationLapsed($expiresAt, $now)) {
                return $ticker;
            }
        }
        return '';
    }

    private static function previousConfirmations(array $info, array $previous): array
    {
        $pending = [];
        foreach ($previous as $attempt) {
            $ticker = self::firstPendingTicker((array) ($info[self::DEPOSIT_STATES][$attempt['nonce']] ?? []));
            if ($ticker !== '') {
                $pending[] = [$ticker, PaymentWindow::fromStored($attempt['expires_at'] ?? null)];
            }
        }
        return $pending;
    }

    private static function firstPendingTicker(array $deposits): string
    {
        foreach ($deposits as $ticker) {
            if (is_string($ticker) && $ticker !== '') {
                return $ticker;
            }
        }
        return '';
    }

    public function callbackUrlFor(string $nonce): ?string
    {
        if ($nonce === '') {
            return null;
        }
        if ($this->nonce !== '' && hash_equals($this->nonce, $nonce)) {
            return $this->callbackUrl;
        }
        foreach ($this->previous as $attempt) {
            if ($attempt['nonce'] !== '' && hash_equals($attempt['nonce'], $nonce)) {
                return is_string($attempt['callback_url'] ?? null) ? $attempt['callback_url'] : '';
            }
        }
        return null;
    }

    public function quoteMatchesOrder(?int $previousAttempt = null): bool
    {
        $quote = $this->quoteFor($previousAttempt);
        if ($quote === [] || $this->orderTotal === []) {
            return true;
        }
        return strtoupper($quote['currency']) === strtoupper((string) $this->orderTotal['currency'])
            && Decimal::compare($quote['amount'], $this->orderTotal['amount']) === 0;
    }

    public function quoteFor(?int $previousAttempt = null): array
    {
        return $previousAttempt === null
            ? $this->quote
            : self::quoteOf(
                (string) ($this->previous[$previousAttempt]['fiat_amount'] ?? ''),
                (string) ($this->previous[$previousAttempt]['fiat_currency'] ?? '')
            );
    }

    private static function quoteOf(string $amount, string $currency): array
    {
        $currency = strtoupper(trim($currency));
        if (!Decimal::isValid($amount) || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            return [];
        }
        return ['amount' => $amount, 'currency' => $currency];
    }

    private static function validMinimum(array $info): ?string
    {
        $minimum = $info[self::MINIMUM] ?? null;
        return is_string($minimum) && Decimal::isValid($minimum) ? $minimum : null;
    }

    public static function attemptInfo(array $opened): array
    {
        return [
            self::NONCE => $opened['nonce'],
            self::ADDRESS => $opened['address_in'],
            self::TICKER => $opened['ticker'],
            self::EXPECTED => $opened['expected'],
            self::MINIMUM => $opened['minimum'] ?? '',
            self::EXPIRES_AT => $opened['expires_at'],
            self::CALLBACK_URL => (string) ($opened['callback_url'] ?? ''),
            self::FIAT_AMOUNT => (string) ($opened['fiat_amount'] ?? ''),
            self::FIAT_CURRENCY => (string) ($opened['fiat_currency'] ?? ''),
            self::RECEIVED => '0',
            self::PAID => '0',
        ];
    }

    public static function supersededInfo(array $info, array $opened): array
    {
        $previous = is_array($info[self::PREVIOUS] ?? null) ? $info[self::PREVIOUS] : [];
        $previous[] = [
            'nonce' => (string) ($info[self::NONCE] ?? ''),
            'address' => (string) ($info[self::ADDRESS] ?? ''),
            'ticker' => (string) ($info[self::TICKER] ?? ''),
            'expected' => (string) ($info[self::EXPECTED] ?? ''),
            'received' => (string) ($info[self::RECEIVED] ?? '0'),
            'expires_at' => (string) ($info[self::EXPIRES_AT] ?? ''),
            'callback_url' => (string) ($info[self::CALLBACK_URL] ?? ''),
            'fiat_amount' => (string) ($info[self::FIAT_AMOUNT] ?? ''),
            'fiat_currency' => (string) ($info[self::FIAT_CURRENCY] ?? ''),
        ];
        return [self::PREVIOUS => $previous] + self::attemptInfo($opened);
    }
}
