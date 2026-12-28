<?php

declare(strict_types=1);

namespace Suawave\Payment\Core;

class CallbackKeys implements PublicKeyProviderInterface
{
    public const LIVE = 'live';
    public const TEST = 'test';
    public const REFETCH_COOLDOWN_SECONDS = 300;
    public const FIRST_FETCH_COOLDOWN_SECONDS = 30;

    private \Closure $fetch;
    private \Closure $clock;

    public function __construct(
        private readonly CallbackKeyStoreInterface $store,
        private readonly string $mode,
        callable $fetch,
        private readonly SignatureVerifier $verifier,
        ?callable $clock = null
    ) {
        $this->fetch = \Closure::fromCallable($fetch);
        $this->clock = $clock === null ? static fn (): int => time() : \Closure::fromCallable($clock);
    }

    public function pinned(): string
    {
        $pinned = $this->stored('pinned');
        if ($pinned !== '') {
            return $pinned;
        }
        if (!$this->store->claimRefresh($this->mode, ($this->clock)(), self::FIRST_FETCH_COOLDOWN_SECONDS)) {
            return '';
        }
        $fetched = $this->fetchUsable();
        if ($fetched !== '') {
            $this->store->promote($this->mode, $fetched);
        }
        return $fetched;
    }

    public function stored(string $slot): string
    {
        $pem = (string) ($this->store->read($this->mode)[$slot] ?? '');
        return $this->verifier->isUsable($pem) ? $pem : '';
    }

    public function candidate(): string
    {
        $candidate = $this->stored('candidate');
        return $candidate !== $this->stored('pinned') ? $candidate : '';
    }

    public function refetch(): string
    {
        $pinned = $this->stored('pinned');
        if ($pinned === '') {
            return '';
        }
        if (!$this->store->claimRefresh($this->mode, ($this->clock)(), self::REFETCH_COOLDOWN_SECONDS)) {
            return '';
        }
        $fetched = $this->fetchUsable();
        if ($fetched === '' || $fetched === $pinned) {
            return '';
        }
        $this->store->saveCandidate($this->mode, $fetched);
        return $fetched;
    }

    public function promote(string $pem): void
    {
        if ($this->verifier->isUsable($pem)) {
            $this->store->promote($this->mode, $pem);
        }
    }

    private function fetchUsable(): string
    {
        try {
            $pem = PublicKey::normalize((string) ($this->fetch)());
        } catch (GatewayException | \InvalidArgumentException $failure) {
            return '';
        }
        return $this->verifier->isUsable($pem) ? $pem : '';
    }
}
