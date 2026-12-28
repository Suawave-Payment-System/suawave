<?php

declare(strict_types=1);

namespace Suawave;

final class OpenCartSettings
{
    public const LIVE_BASE_URL = 'https://api.suawave.com';
    public const CALLBACK_ROUTE = 'index.php?route=extension/suawave/payment/suawave.callback';
    public const DEFAULT_TITLE = 'Pay with crypto';

    private \Closure $get;

    public function __construct(callable $get)
    {
        $this->get = \Closure::fromCallable($get);
    }

    public static function fromConfig(object $config): self
    {
        return new self(static fn (string $key): mixed => $config->get('payment_suawave_' . $key));
    }

    public function value(string $key): string
    {
        $value = ($this->get)($key);
        return is_scalar($value) ? trim((string) $value) : '';
    }

    public function wallets(): array
    {
        $wallets = [];
        foreach (Networks::ALL as $spec) {
            $wallets[$spec['field']] = $this->value($spec['field']);
        }
        return $wallets;
    }

    public function coins(): array
    {
        return Networks::coins($this->wallets());
    }

    public function walletFor(string $ticker): string
    {
        return Networks::walletFor($this->wallets(), $ticker);
    }

    public function testMode(): bool
    {
        return TestMode::enabled(($this->get)('test_mode'));
    }

    public function baseUrl(): string
    {
        return TestMode::baseUrl($this->testMode(), self::LIVE_BASE_URL);
    }

    public function title(): string
    {
        $title = $this->value('title');
        return $title === '' ? self::DEFAULT_TITLE : $title;
    }

    public static function optionCode(string $ticker): string
    {
        return str_replace('/', '_', $ticker);
    }

    public function tickerForMethod(string $methodCode): string
    {
        $coins = $this->coins();
        $option = substr($methodCode, (int) strpos($methodCode, '.') + 1);
        foreach (array_keys($coins) as $ticker) {
            if (self::optionCode($ticker) === $option) {
                return $ticker;
            }
        }
        if ($option === 'suawave' && count($coins) === 1) {
            return (string) array_key_first($coins);
        }
        return '';
    }

    public function tickerForOrder(string $methodCode, ?string $previousTicker): string
    {
        if ($previousTicker !== null && $previousTicker !== '') {
            return $this->walletFor($previousTicker) !== '' ? $previousTicker : '';
        }
        return $this->tickerForMethod($methodCode);
    }

    public function keys(HttpTransport $transport, KeyStorage $storage, ?callable $clock = null): CallbackKeys
    {
        return new CallbackKeys($this->baseUrl(), $this->testMode(), $transport, $storage, $clock);
    }

    public function adoptLegacyKey(CallbackKeys $keys): void
    {
        $keys->adopt($this->value($this->testMode() ? 'test_public_key' : 'public_key'));
    }

    public static function migrateLegacy(array $settings): array
    {
        $payout = trim((string) ($settings['payment_suawave_payout_address'] ?? ''));
        $ticker = strtolower(trim((string) ($settings['payment_suawave_ticker'] ?? '')));
        $network = Networks::forTicker($ticker === '' ? 'trc20/usdt' : $ticker);
        if ($payout !== '' && $network !== null) {
            $key = 'payment_suawave_' . Networks::fieldFor($network);
            if (trim((string) ($settings[$key] ?? '')) === '') {
                $settings[$key] = $payout;
            }
        }
        return $settings;
    }
}
