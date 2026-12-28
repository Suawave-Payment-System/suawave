<?php

declare(strict_types=1);

namespace Suawave;

final class CallbackKeys implements PublicKeyProvider
{
    public const RETRY_SECONDS = 300;
    public const LIVE_STATE = 'key_live';
    public const TEST_STATE = 'key_test';
    public const LIVE_SLOT = 'refresh_live';
    public const TEST_SLOT = 'refresh_test';

    private \Closure $clock;

    public function __construct(
        private readonly string $baseUrl,
        private readonly bool $testMode,
        private readonly HttpTransport $transport,
        private readonly KeyStorage $storage,
        ?callable $clock = null
    ) {
        $this->clock = $clock === null ? static fn (): int => time() : \Closure::fromCallable($clock);
    }

    public static function stateName(bool $testMode): string
    {
        return $testMode ? self::TEST_STATE : self::LIVE_STATE;
    }

    public static function slotName(bool $testMode): string
    {
        return $testMode ? self::TEST_SLOT : self::LIVE_SLOT;
    }

    public static function isUsable(string $pem): bool
    {
        if ($pem === '') {
            return false;
        }
        try {
            new SignatureVerifier($pem);
        } catch (InvalidPublicKey) {
            return false;
        }
        return true;
    }

    public function current(): string
    {
        $pem = (string) ($this->state()['pem'] ?? '');
        return self::isUsable($pem) ? $pem : '';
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

    public function retryIn(): int
    {
        $claimed = $this->storage->claimedAt(self::slotName($this->testMode));
        if ($claimed === null) {
            return 0;
        }
        return max(0, $claimed + self::RETRY_SECONDS - ($this->clock)());
    }

    public function adopt(string $pem): void
    {
        $pem = PublicKey::normalize($pem);
        if ($this->current() === '' && self::isUsable($pem)) {
            $this->write(['pem' => $pem]);
        }
    }

    public function candidate(): string
    {
        $current = $this->current();
        if ($current === '') {
            return '';
        }
        $stored = (string) ($this->state()['candidate'] ?? '');
        $stored = $stored !== $current && self::isUsable($stored) ? $stored : '';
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
        if (self::isUsable($pem)) {
            $this->write(['pem' => $pem]);
        }
    }

    private function claimSlot(int $window): bool
    {
        return $this->storage->claim(self::slotName($this->testMode), ($this->clock)(), $window);
    }

    private function fetch(): string
    {
        try {
            $response = $this->transport->get(rtrim($this->baseUrl, '/') . '/pubkey/');
        } catch (\Throwable) {
            return '';
        }
        $body = json_decode($response->body, true, 8);
        if ($response->status !== 200 || !is_array($body) || !is_string($body['pubkey'] ?? null)) {
            return '';
        }
        if ((($body['livemode'] ?? null) === '0') !== $this->testMode) {
            return '';
        }
        $pem = PublicKey::normalize($body['pubkey']);
        return self::isUsable($pem) ? $pem : '';
    }

    private function state(): array
    {
        return $this->storage->load(self::stateName($this->testMode));
    }

    private function write(array $state): void
    {
        $this->storage->save(self::stateName($this->testMode), $state);
    }
}
