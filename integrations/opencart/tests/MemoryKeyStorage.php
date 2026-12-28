<?php

declare(strict_types=1);

namespace Suawave\Tests;

use Suawave\KeyStorage;

final class MemoryKeyStorage implements KeyStorage
{
    public array $states = [];
    public array $slots = [];
    public array $claims = [];

    public function load(string $name): array
    {
        return $this->states[$name] ?? [];
    }

    public function save(string $name, array $state): void
    {
        $this->states[$name] = $state;
    }

    public function claim(string $name, int $now, int $window): bool
    {
        $granted = !isset($this->slots[$name]) || $this->slots[$name] <= $now - $window;
        $this->claims[] = [$name, $now, $window, $granted];
        if ($granted) {
            $this->slots[$name] = $now;
        }
        return $granted;
    }

    public function claimedAt(string $name): ?int
    {
        return $this->slots[$name] ?? null;
    }
}
