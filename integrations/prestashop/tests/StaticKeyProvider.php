<?php

declare(strict_types=1);

namespace Suawave\Tests;

use Suawave\PublicKeyProvider;

final class StaticKeyProvider implements PublicKeyProvider
{
    public int $refreshes = 0;
    public array $pinned = [];

    public function __construct(private string $cached, private readonly string $fresh)
    {
    }

    public function current(): string
    {
        return $this->cached;
    }

    public function candidate(): string
    {
        $this->refreshes++;
        return $this->fresh !== $this->cached ? $this->fresh : '';
    }

    public function pin(string $pem): void
    {
        $this->pinned[] = $pem;
        $this->cached = $pem;
    }
}
