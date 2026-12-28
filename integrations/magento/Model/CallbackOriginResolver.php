<?php

declare(strict_types=1);

namespace Suawave\Payment\Model;

use Suawave\Payment\Core\PaymentLedgerInterface;

class CallbackOriginResolver
{
    public function __construct(
        private readonly Config $config,
        private readonly PaymentLedgerInterface $ledger
    ) {
    }

    public function resolve(string $orderReference, string $nonce): string
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $orderReference) !== 1 || $nonce === '') {
            return $this->config->callbackOrigin();
        }
        $payment = $this->ledger->find($orderReference);
        if ($payment === null) {
            return $this->config->callbackOrigin();
        }
        $storeId = $payment->storeId;
        $stored = $payment->callbackUrlFor($nonce);
        $origin = $stored === null ? '' : Config::originOf($stored);
        if ($origin !== '') {
            return $origin;
        }
        $legacy = $stored === null ? '' : $this->config->legacyCallbackOrigin($storeId);
        return $legacy !== '' ? $legacy : $this->config->callbackOrigin($storeId);
    }
}
