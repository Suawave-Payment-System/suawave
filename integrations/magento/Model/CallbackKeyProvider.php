<?php

declare(strict_types=1);

namespace Suawave\Payment\Model;

use Suawave\Payment\Core\CallbackKeys;
use Suawave\Payment\Core\CallbackKeyStoreInterface;
use Suawave\Payment\Core\PublicKeyProviderInterface;
use Suawave\Payment\Core\SignatureVerifier;

class CallbackKeyProvider implements PublicKeyProviderInterface
{
    public function __construct(
        private readonly Config $config,
        private readonly CallbackKeyStoreInterface $store,
        private readonly SignatureVerifier $verifier
    ) {
    }

    public function pinned(): string
    {
        return $this->keys()->pinned();
    }

    public function candidate(): string
    {
        return $this->keys()->candidate();
    }

    public function refetch(): string
    {
        return $this->keys()->refetch();
    }

    public function promote(string $pem): void
    {
        $this->keys()->promote($pem);
    }

    private function keys(): CallbackKeys
    {
        $test = $this->config->testMode();
        return new CallbackKeys(
            $this->store,
            $test ? CallbackKeys::TEST : CallbackKeys::LIVE,
            fn (): string => $this->config->client()->publicKey($test),
            $this->verifier
        );
    }
}
