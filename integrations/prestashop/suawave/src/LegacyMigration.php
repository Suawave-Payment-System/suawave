<?php

declare(strict_types=1);

namespace Suawave;

final class LegacyMigration
{
    public const PAYOUT = 'SUAWAVE_PAYOUT';
    public const TICKER = 'SUAWAVE_TICKER';

    public static function names(): array
    {
        $names = [self::PAYOUT, self::TICKER];
        foreach (array_keys(Networks::ALL) as $network) {
            $names[] = self::walletSetting($network);
        }
        return $names;
    }

    public static function writes(array $rows, bool $multishop): array
    {
        $values = [];
        $scopes = ['0:0' => [0, 0]];
        foreach ($rows as $row) {
            $group = (int) ($row['id_shop_group'] ?? 0);
            $shop = (int) ($row['id_shop'] ?? 0);
            if (!$multishop && ($group !== 0 || $shop !== 0)) {
                continue;
            }
            $name = (string) $row['name'];
            $values[$name][$group . ':' . $shop] = trim((string) ($row['value'] ?? ''));
            if ($name === self::PAYOUT || $name === self::TICKER) {
                $scopes[$group . ':' . $shop] = [$group, $shop];
            }
        }
        uasort($scopes, static fn (array $a, array $b): int => [$a[1] !== 0, $a[0] !== 0, $a[0], $a[1]] <=> [$b[1] !== 0, $b[0] !== 0, $b[0], $b[1]]);
        $wallets = [];
        foreach (array_keys(Networks::ALL) as $network) {
            $wallets[$network] = $values[self::walletSetting($network)] ?? [];
        }
        $written = [];
        $writes = [];
        foreach ($scopes as $scope => [$group, $shop]) {
            $own = self::effective($values, $group, $shop);
            foreach (array_keys(Networks::ALL) as $network) {
                if (($wallets[$network][$scope] ?? '') !== '') {
                    continue;
                }
                [$current, $source] = self::resolveWithSource($wallets[$network], $group, $shop);
                if ($own !== null && $own[0] === $network) {
                    $wanted = $own[1];
                } elseif ($current !== '' && $source !== null && isset($written[$network][$source])) {
                    $wanted = '';
                } else {
                    continue;
                }
                if ($current === $wanted) {
                    continue;
                }
                $wallets[$network][$scope] = $wanted;
                $written[$network][$scope] = true;
                $writes[] = [self::walletSetting($network), $wanted, $group, $shop];
            }
        }
        return $writes;
    }

    private static function resolveWithSource(array $values, int $group, int $shop): array
    {
        foreach ([$group . ':' . $shop, $group . ':0', '0:0'] as $scope) {
            if (isset($values[$scope])) {
                return [$values[$scope], $scope];
            }
        }
        return ['', null];
    }

    private static function effective(array $values, int $group, int $shop): ?array
    {
        $payout = self::resolve($values[self::PAYOUT] ?? [], $group, $shop);
        $ticker = strtolower(self::resolve($values[self::TICKER] ?? [], $group, $shop));
        $network = Networks::forTicker($ticker === '' ? 'trc20/usdt' : $ticker);
        if ($payout === '' || $network === null || !Networks::isValidAddress($network, $payout)) {
            return null;
        }
        return [$network, $payout];
    }

    private static function resolve(array $values, int $group, int $shop): string
    {
        foreach ([$group . ':' . $shop, $group . ':0', '0:0'] as $scope) {
            if (isset($values[$scope])) {
                return $values[$scope];
            }
        }
        return '';
    }

    private static function walletSetting(string $network): string
    {
        return 'SUAWAVE_' . strtoupper(Networks::fieldFor($network));
    }
}
