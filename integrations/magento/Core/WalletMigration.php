<?php

declare(strict_types=1);

namespace Suawave\Payment\Core;

class WalletMigration
{
    public const PREFIX = 'payment/suawave/';
    public const OLD_DEFAULT_TICKER = 'trc20/usdt';

    private const SCOPE_ORDER = ['default' => 0, 'websites' => 1, 'stores' => 2];

    public static function paths(): array
    {
        $paths = [self::PREFIX . 'payout_address', self::PREFIX . 'ticker'];
        foreach (Networks::fields() as $field) {
            $paths[] = self::PREFIX . $field;
        }
        return $paths;
    }

    public static function plan(array $rows, array $storeWebsites = []): array
    {
        $scopes = ['default|0' => ['scope' => 'default', 'scope_id' => 0, 'values' => []]];
        foreach ($rows as $row) {
            $scope = (string) $row['scope'];
            if (!isset(self::SCOPE_ORDER[$scope])) {
                continue;
            }
            $key = $scope . '|' . (int) $row['scope_id'];
            $scopes[$key] ??= ['scope' => $scope, 'scope_id' => (int) $row['scope_id'], 'values' => []];
            $field = substr((string) $row['path'], strlen(self::PREFIX));
            $scopes[$key]['values'][$field] = trim((string) $row['value']);
        }
        uasort($scopes, static fn (array $a, array $b): int => [self::SCOPE_ORDER[$a['scope']], $a['scope_id']]
            <=> [self::SCOPE_ORDER[$b['scope']], $b['scope_id']]);

        $writes = [];
        foreach ($scopes as $key => $scope) {
            $own = $scope['values'];
            if (!array_key_exists('payout_address', $own) && !array_key_exists('ticker', $own)) {
                continue;
            }
            $chain = self::chain($scope, $storeWebsites);
            $address = self::effective($scopes, $chain, 'payout_address');
            $ticker = strtolower(self::effective($scopes, $chain, 'ticker'));
            $network = $address === '' ? null : self::network($ticker !== '' ? $ticker : self::OLD_DEFAULT_TICKER, $address);
            foreach (Networks::ALL as $candidate => $spec) {
                $field = $spec['field'];
                if (array_key_exists($field, $own)) {
                    continue;
                }
                $wanted = $candidate === $network ? $address : '';
                $inherited = $scope['scope'] === 'default' ? '' : self::effective($scopes, array_slice($chain, 1), $field);
                if ($wanted === $inherited) {
                    continue;
                }
                $writes[] = [
                    'scope' => $scope['scope'],
                    'scope_id' => $scope['scope_id'],
                    'path' => self::PREFIX . $field,
                    'value' => $wanted,
                ];
                $scopes[$key]['values'][$field] = $wanted;
            }
        }
        return $writes;
    }

    private static function chain(array $scope, array $storeWebsites): array
    {
        $chain = [$scope['scope'] . '|' . $scope['scope_id']];
        if ($scope['scope'] === 'stores' && isset($storeWebsites[$scope['scope_id']])) {
            $chain[] = 'websites|' . (int) $storeWebsites[$scope['scope_id']];
        }
        if ($scope['scope'] !== 'default') {
            $chain[] = 'default|0';
        }
        return $chain;
    }

    private static function effective(array $scopes, array $chain, string $field): string
    {
        foreach ($chain as $key) {
            if (isset($scopes[$key]) && array_key_exists($field, $scopes[$key]['values'])) {
                return $scopes[$key]['values'][$field];
            }
        }
        return '';
    }

    private static function network(string $ticker, string $address): ?string
    {
        $network = Networks::forTicker($ticker);
        if ($network !== null && Networks::isValidAddress($network, $address)) {
            return $network;
        }
        if (Networks::isValidAddress('tron', $address)) {
            return 'tron';
        }
        if (Networks::isValidAddress('bsc', $address)) {
            return str_starts_with($ticker, 'erc20/') ? 'eth' : 'bsc';
        }
        return null;
    }
}
