<?php

declare(strict_types=1);

namespace Suawave\Payment\Core;

interface PublicKeyProviderInterface
{
    public function pinned(): string;

    public function candidate(): string;

    public function refetch(): string;

    public function promote(string $pem): void;
}
