<?php

declare(strict_types=1);

namespace Suawave\Payment\Test\Unit;

use Suawave\Payment\Core\WalletMigration;
use Suawave\Payment\Setup\Patch\Data\MigrateWalletSettings;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use PHPUnit\Framework\TestCase;

final class WalletMigrationTest extends TestCase
{
    public function testDefaultTronSettingsMoveToTheTronWallet(): void
    {
        self::assertSame([$this->write('default', 0, 'wallet_tron', ShopConfig::TRON)], WalletMigration::plan([
            $this->row('default', 0, 'payout_address', ' ' . ShopConfig::TRON . ' '),
            $this->row('default', 0, 'ticker', 'trc20/usdt'),
        ]));
    }

    public function testMissingTickerFallsBackToTheOldDefaultTicker(): void
    {
        self::assertSame(
            [$this->write('default', 0, 'wallet_tron', ShopConfig::TRON)],
            WalletMigration::plan([$this->row('default', 0, 'payout_address', ShopConfig::TRON)])
        );
    }

    public function testBscAndEthTickersPickTheirNetwork(): void
    {
        self::assertSame([$this->write('default', 0, 'wallet_bsc', ShopConfig::EVM)], WalletMigration::plan([
            $this->row('default', 0, 'payout_address', ShopConfig::EVM),
            $this->row('default', 0, 'ticker', 'BEP20/USDT'),
        ]));
        self::assertSame([$this->write('default', 0, 'wallet_eth', ShopConfig::EVM)], WalletMigration::plan([
            $this->row('default', 0, 'payout_address', ShopConfig::EVM),
            $this->row('default', 0, 'ticker', 'erc20/usdc'),
        ]));
    }

    public function testAddressThatDoesNotFitTheTickerGoesToTheNetworkItBelongsTo(): void
    {
        self::assertSame([$this->write('default', 0, 'wallet_bsc', ShopConfig::EVM)], WalletMigration::plan([
            $this->row('default', 0, 'payout_address', ShopConfig::EVM),
            $this->row('default', 0, 'ticker', 'trc20/usdt'),
        ]));
        self::assertSame([$this->write('default', 0, 'wallet_tron', ShopConfig::TRON)], WalletMigration::plan([
            $this->row('default', 0, 'payout_address', ShopConfig::TRON),
            $this->row('default', 0, 'ticker', 'bep20/usdt'),
        ]));
    }

    public function testWebsiteScopeUsesItsOwnTickerOrTheDefaultOneAndClearsTheInheritedWallet(): void
    {
        self::assertSame([
            $this->write('default', 0, 'wallet_tron', ShopConfig::TRON),
            $this->write('websites', 1, 'wallet_tron', ''),
            $this->write('websites', 1, 'wallet_bsc', ShopConfig::EVM),
            $this->write('websites', 2, 'wallet_tron', ''),
            $this->write('websites', 2, 'wallet_eth', ShopConfig::EVM),
        ], WalletMigration::plan([
            $this->row('websites', 2, 'ticker', 'erc20/usdt'),
            $this->row('websites', 1, 'payout_address', ShopConfig::EVM),
            $this->row('default', 0, 'payout_address', ShopConfig::TRON),
            $this->row('default', 0, 'ticker', 'trc20/usdt'),
            $this->row('websites', 2, 'payout_address', ShopConfig::EVM),
        ]));
    }

    public function testWebsiteWithItsOwnWalletNeverInheritsTheDefaultWallet(): void
    {
        $rows = [
            $this->row('default', 0, 'payout_address', ShopConfig::TRON),
            $this->row('default', 0, 'ticker', 'trc20/usdt'),
            $this->row('websites', 7, 'payout_address', ShopConfig::EVM),
            $this->row('websites', 7, 'ticker', 'bep20/usdt'),
        ];
        $resolved = $this->resolve(array_merge($rows, $this->asRows(WalletMigration::plan($rows))));
        self::assertSame(['wallet_tron' => ShopConfig::TRON, 'wallet_bsc' => '', 'wallet_eth' => ''], $resolved['default|0']);
        self::assertSame(['wallet_tron' => '', 'wallet_bsc' => ShopConfig::EVM, 'wallet_eth' => ''], $resolved['websites|7']);
        self::assertSame(['bep20/usdt', 'bep20/usdc'], array_keys(\Suawave\Payment\Core\Networks::coins($resolved['websites|7'])));
    }

    public function testWebsiteThatRepeatsTheDefaultSettingsGetsNoRows(): void
    {
        self::assertSame([$this->write('default', 0, 'wallet_tron', ShopConfig::TRON)], WalletMigration::plan([
            $this->row('default', 0, 'payout_address', ShopConfig::TRON),
            $this->row('websites', 1, 'payout_address', ShopConfig::TRON),
            $this->row('websites', 1, 'ticker', 'trc20/usdt'),
        ]));
    }

    public function testWebsiteOverrideOnTheSameNetworkWritesOnlyThatWallet(): void
    {
        $other = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
        self::assertTrue(\Suawave\Payment\Core\Networks::isValidAddress('tron', $other));
        self::assertSame([
            $this->write('default', 0, 'wallet_tron', ShopConfig::TRON),
            $this->write('websites', 1, 'wallet_tron', $other),
        ], WalletMigration::plan([
            $this->row('default', 0, 'payout_address', ShopConfig::TRON),
            $this->row('websites', 1, 'payout_address', $other),
        ]));
    }

    public function testWebsiteWithAnUnusableAddressStaysWithoutAWallet(): void
    {
        self::assertSame([
            $this->write('default', 0, 'wallet_tron', ShopConfig::TRON),
            $this->write('websites', 1, 'wallet_tron', ''),
        ], WalletMigration::plan([
            $this->row('default', 0, 'payout_address', ShopConfig::TRON),
            $this->row('websites', 1, 'payout_address', 'broken'),
        ]));
    }

    public function testStoreScopeInheritsFromItsWebsite(): void
    {
        $other = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
        self::assertSame([
            $this->write('default', 0, 'wallet_tron', ShopConfig::TRON),
            $this->write('websites', 1, 'wallet_tron', ''),
            $this->write('websites', 1, 'wallet_bsc', ShopConfig::EVM),
            $this->write('stores', 3, 'wallet_tron', $other),
            $this->write('stores', 3, 'wallet_bsc', ''),
        ], WalletMigration::plan([
            $this->row('default', 0, 'payout_address', ShopConfig::TRON),
            $this->row('websites', 1, 'payout_address', ShopConfig::EVM),
            $this->row('websites', 1, 'ticker', 'bep20/usdt'),
            $this->row('stores', 3, 'payout_address', $other),
            $this->row('stores', 3, 'ticker', 'trc20/usdt'),
        ], [3 => '1']));
    }

    public function testInvalidEmptyOrAlreadyMigratedValuesWriteNothing(): void
    {
        self::assertSame([], WalletMigration::plan([]));
        self::assertSame([], WalletMigration::plan([$this->row('default', 0, 'payout_address', '')]));
        self::assertSame([], WalletMigration::plan([$this->row('default', 0, 'payout_address', 'not-a-wallet')]));
        self::assertSame([], WalletMigration::plan([
            $this->row('default', 0, 'payout_address', ShopConfig::TRON),
            $this->row('default', 0, 'wallet_tron', 'TAlreadySetByTheMerchant'),
        ]));
        self::assertSame([], WalletMigration::plan([$this->row('default', 0, 'ticker', 'bep20/usdt')]));
    }

    public function testDataPatchReadsOnlyTheOldAndNewPathsAndInsertsThePlan(): void
    {
        $connection = new class {
            public array $inserted = [];
            public array $where = [];

            public function select()
            {
                return $this;
            }

            public function from($table, $columns)
            {
                return $this;
            }

            public function where($condition, $value)
            {
                $this->where = [$condition, $value];
                return $this;
            }

            public function fetchPairs($select)
            {
                return [1 => '1', 3 => '1'];
            }

            public function fetchAll($select)
            {
                return [
                    ['scope' => 'default', 'scope_id' => '0', 'path' => 'payment/suawave/payout_address', 'value' => ShopConfig::EVM],
                    ['scope' => 'default', 'scope_id' => '0', 'path' => 'payment/suawave/ticker', 'value' => 'bep20/usdt'],
                ];
            }

            public function insert($table, array $row)
            {
                $this->inserted[] = [$table, $row];
                return 1;
            }
        };
        $setup = new class ($connection) implements ModuleDataSetupInterface {
            public function __construct(private object $connection)
            {
            }

            public function getConnection()
            {
                return $this->connection;
            }

            public function getTable($tableName)
            {
                return 'prefix_' . $tableName;
            }
        };
        (new MigrateWalletSettings($setup))->apply();
        self::assertSame('path IN (?)', $connection->where[0]);
        self::assertSame([
            'payment/suawave/payout_address',
            'payment/suawave/ticker',
            'payment/suawave/wallet_tron',
            'payment/suawave/wallet_bsc',
            'payment/suawave/wallet_eth',
        ], $connection->where[1]);
        self::assertSame([['prefix_core_config_data', $this->write('default', 0, 'wallet_bsc', ShopConfig::EVM)]], $connection->inserted);
        self::assertSame([], MigrateWalletSettings::getDependencies());
    }

    private function asRows(array $writes): array
    {
        return array_map(static fn (array $w): array => ['scope' => $w['scope'], 'scope_id' => (string) $w['scope_id'], 'path' => $w['path'], 'value' => $w['value']], $writes);
    }

    private function resolve(array $rows): array
    {
        $values = [];
        foreach ($rows as $row) {
            $values[$row['scope'] . '|' . $row['scope_id']][substr($row['path'], strlen('payment/suawave/'))] = $row['value'];
        }
        $resolved = [];
        foreach (array_keys($values) as $key) {
            foreach (['wallet_tron', 'wallet_bsc', 'wallet_eth'] as $field) {
                $resolved[$key][$field] = $values[$key][$field] ?? ($values['default|0'][$field] ?? '');
            }
        }
        return $resolved;
    }

    private function row(string $scope, int $scopeId, string $field, string $value): array
    {
        return ['scope' => $scope, 'scope_id' => (string) $scopeId, 'path' => 'payment/suawave/' . $field, 'value' => $value];
    }

    private function write(string $scope, int $scopeId, string $field, string $value): array
    {
        return ['scope' => $scope, 'scope_id' => $scopeId, 'path' => 'payment/suawave/' . $field, 'value' => $value];
    }
}
