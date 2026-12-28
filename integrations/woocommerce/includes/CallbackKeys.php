<?php

declare(strict_types=1);

namespace Suawave;

if (!defined('ABSPATH')) {
    exit;
}

final class CallbackKeys
{
    public const RETRY_SECONDS = 300;
    public const LIVE_OPTION = 'suawave_callback_key_live';
    public const TEST_OPTION = 'suawave_callback_key_test';
    public const LIVE_SLOT = 'suawave_key_refresh_live';
    public const TEST_SLOT = 'suawave_key_refresh_test';

    private \Closure $transport;
    private \Closure $load;
    private \Closure $save;
    private \Closure $claim;
    private \Closure $clock;
    private ?\Closure $claimedAt;

    public function __construct(
        private string $baseUrl,
        private bool $testMode,
        callable $transport,
        callable $load,
        callable $save,
        callable $claim,
        ?callable $clock = null,
        ?callable $claimedAt = null
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->transport = \Closure::fromCallable($transport);
        $this->load = \Closure::fromCallable($load);
        $this->save = \Closure::fromCallable($save);
        $this->claim = \Closure::fromCallable($claim);
        $this->clock = $clock === null ? static fn (): int => time() : \Closure::fromCallable($clock);
        $this->claimedAt = $claimedAt === null ? null : \Closure::fromCallable($claimedAt);
    }

    public static function optionName(bool $testMode): string
    {
        return $testMode ? self::TEST_OPTION : self::LIVE_OPTION;
    }

    public static function slotName(bool $testMode): string
    {
        return $testMode ? self::TEST_SLOT : self::LIVE_SLOT;
    }

    public function current(): string
    {
        $pem = (string) ($this->state()['pem'] ?? '');
        return CallbackVerifier::isUsableKey($pem) ? $pem : '';
    }

    public function ensure(): string
    {
        $current = $this->current();
        if ($current !== '') {
            return $current;
        }
        if (!$this->claimSlot(self::RETRY_SECONDS)) {
            return '';
        }
        $fetched = $this->fetch();
        if ($fetched !== '') {
            $this->write(['pem' => $fetched]);
        }
        return $fetched;
    }

    public function secondsUntilRetry(): int
    {
        if ($this->claimedAt === null) {
            return 0;
        }
        $claimed = ($this->claimedAt)(self::slotName($this->testMode));
        if (!is_int($claimed)) {
            return 0;
        }
        return max(0, $claimed + self::RETRY_SECONDS - ($this->clock)());
    }

    public function candidate(): string
    {
        $current = $this->current();
        if ($current === '') {
            return '';
        }
        $state = $this->state();
        $stored = (string) ($state['candidate'] ?? '');
        $stored = $stored !== $current && CallbackVerifier::isUsableKey($stored) ? $stored : '';
        if (!$this->claimSlot(self::RETRY_SECONDS)) {
            return $stored;
        }
        $fetched = $this->fetch();
        if ($fetched === '') {
            return $stored;
        }
        $state = $this->state();
        if ($fetched === $current) {
            unset($state['candidate']);
            $this->write($state);
            return '';
        }
        $state['candidate'] = $fetched;
        $this->write($state);
        return $fetched;
    }

    public function pin(string $pem): void
    {
        if (CallbackVerifier::isUsableKey($pem)) {
            $this->write(['pem' => $pem]);
        }
    }

    private function claimSlot(int $window): bool
    {
        return (bool) ($this->claim)(self::slotName($this->testMode), ($this->clock)(), $window);
    }

    private function fetch(): string
    {
        try {
            [$status, $raw] = ($this->transport)($this->baseUrl . '/pubkey/');
        } catch (\Throwable $failure) {
            return '';
        }
        $body = json_decode((string) $raw, true, 8);
        if ((int) $status !== 200 || !is_array($body) || !is_string($body['pubkey'] ?? null)) {
            return '';
        }
        if ((($body['livemode'] ?? null) === '0') !== $this->testMode) {
            return '';
        }
        $pem = PublicKey::normalize($body['pubkey']);
        return CallbackVerifier::isUsableKey($pem) ? $pem : '';
    }

    private function state(): array
    {
        $stored = ($this->load)(self::optionName($this->testMode));
        return is_array($stored) ? $stored : [];
    }

    private function write(array $state): void
    {
        ($this->save)(self::optionName($this->testMode), $state);
    }
}
