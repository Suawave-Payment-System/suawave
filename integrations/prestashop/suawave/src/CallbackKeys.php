<?php

declare(strict_types=1);

namespace Suawave;

final class CallbackKeys implements PublicKeyProvider
{
    public const RETRY_SECONDS = 300;
    public const LIVE_SLOT = 'pubkey_live';
    public const TEST_SLOT = 'pubkey_test';

    private \Closure $load;
    private \Closure $save;
    private \Closure $claim;
    private \Closure $clock;
    private ?\Closure $claimedAt;

    public function __construct(
        private readonly GatewayClient $client,
        private readonly bool $testMode,
        callable $load,
        callable $save,
        callable $claim,
        ?callable $clock = null,
        ?callable $claimedAt = null
    ) {
        $this->load = \Closure::fromCallable($load);
        $this->save = \Closure::fromCallable($save);
        $this->claim = \Closure::fromCallable($claim);
        $this->clock = $clock === null ? static fn (): int => time() : \Closure::fromCallable($clock);
        $this->claimedAt = $claimedAt === null ? null : \Closure::fromCallable($claimedAt);
    }

    public static function slotName(bool $testMode): string
    {
        return $testMode ? self::TEST_SLOT : self::LIVE_SLOT;
    }

    public function stored(): string
    {
        $pem = PublicKey::normalize((string) ($this->state()['pem'] ?? ''));
        return self::isUsable($pem) ? $pem : '';
    }

    public function current(): string
    {
        return $this->ensure();
    }

    public function ensure(): string
    {
        $stored = $this->stored();
        if ($stored !== '') {
            return $stored;
        }
        if (!$this->claimSlot(self::RETRY_SECONDS)) {
            return '';
        }
        $fetched = $this->fetch();
        if ($fetched !== '') {
            $this->write(['pem' => $fetched, 'candidate' => '']);
        }
        return $fetched;
    }

    public function retryIn(): int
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
        $stored = $this->stored();
        if ($stored === '') {
            return '';
        }
        $kept = PublicKey::normalize((string) ($this->state()['candidate'] ?? ''));
        $kept = $kept !== $stored && self::isUsable($kept) ? $kept : '';
        if (!$this->claimSlot(self::RETRY_SECONDS)) {
            return $kept;
        }
        $fetched = $this->fetch();
        if ($fetched === '') {
            return $kept;
        }
        $fresh = $fetched === $stored ? '' : $fetched;
        $this->write(['pem' => $stored, 'candidate' => $fresh]);
        return $fresh;
    }

    public function pin(string $pem): void
    {
        $pem = PublicKey::normalize($pem);
        if (self::isUsable($pem)) {
            $this->write(['pem' => $pem, 'candidate' => '']);
        }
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

    private function claimSlot(int $window): bool
    {
        return (bool) ($this->claim)(self::slotName($this->testMode), ($this->clock)(), $window);
    }

    private function fetch(): string
    {
        try {
            $pem = PublicKey::normalize($this->client->publicKey($this->testMode));
        } catch (GatewayException) {
            return '';
        }
        return self::isUsable($pem) ? $pem : '';
    }

    private function state(): array
    {
        $stored = ($this->load)();
        return is_array($stored) ? $stored : [];
    }

    private function write(array $state): void
    {
        ($this->save)($state);
    }
}
