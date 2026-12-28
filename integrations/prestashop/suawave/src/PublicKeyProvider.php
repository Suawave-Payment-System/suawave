<?php

declare(strict_types=1);

namespace Suawave;

interface PublicKeyProvider
{
    public function current(): string;

    public function candidate(): string;

    public function pin(string $pem): void;
}
