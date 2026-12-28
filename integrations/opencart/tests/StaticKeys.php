<?php

declare(strict_types=1);

namespace Suawave\Tests;

use Suawave\PublicKeyProvider;

final class StaticKeys implements PublicKeyProvider
{
    public array $pinned = [];
    public int $candidateCalls = 0;

    public function __construct(private string $current, private string $candidate = '')
    {
    }

    public function current(): string
    {
        return $this->current;
    }

    public function candidate(): string
    {
        $this->candidateCalls++;
        return $this->candidate;
    }

    public function pin(string $pem): void
    {
        $this->pinned[] = $pem;
        $this->current = $pem;
    }
}
