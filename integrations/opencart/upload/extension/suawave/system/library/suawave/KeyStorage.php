<?php

declare(strict_types=1);

namespace Suawave;

interface KeyStorage
{
    public function load(string $name): array;

    public function save(string $name, array $state): void;

    public function claim(string $name, int $now, int $window): bool;

    public function claimedAt(string $name): ?int;
}
