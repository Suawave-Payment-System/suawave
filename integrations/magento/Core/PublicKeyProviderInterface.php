<?php

declare(strict_types=1);

namespace Suawave\Payment\Core;

interface PublicKeyProviderInterface
{
    public function current(): string;

    public function refresh(): string;
}
