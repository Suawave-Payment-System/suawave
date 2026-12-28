<?php

declare(strict_types=1);

namespace Suawave\Tests;

use PHPUnit\Framework\TestCase;
use Suawave\LegacyMigration;

final class LegacyMigrationTest extends TestCase
{
    private const TRON_A = 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7RK';
    private const TRON_B = 'TYJPRrdB5APNeRs4R7fYZSwW3TcrTKw2gx';
    private const BSC = '0xd633124153b8a87ce7eb583841da8f696f1a001d';

    public function testEveryShopGroupAndGlobalPayoutMovesIntoItsOwnScope(): void
    {
        $writes = LegacyMigration::writes([
            $this->row('SUAWAVE_PAYOUT', self::TRON_A, null, null),
            $this->row('SUAWAVE_PAYOUT', self::TRON_B, 1, 2),
            $this->row('SUAWAVE_PAYOUT', self::BSC, 1, 3),
            $this->row('SUAWAVE_TICKER', 'bep20/usdt', 1, 3),
            $this->row('SUAWAVE_PAYOUT', self::BSC, 2, null),
            $this->row('SUAWAVE_TICKER', 'BEP20/USDC', 2, null),
        ], true);

        $this->assertSame([
            ['SUAWAVE_WALLET_TRON', self::TRON_A, 0, 0],
            ['SUAWAVE_WALLET_TRON', '', 2, 0],
            ['SUAWAVE_WALLET_BSC', self::BSC, 2, 0],
            ['SUAWAVE_WALLET_TRON', self::TRON_B, 1, 2],
            ['SUAWAVE_WALLET_TRON', '', 1, 3],
            ['SUAWAVE_WALLET_BSC', self::BSC, 1, 3],
        ], $writes);
    }

    public function testShopTickerOverrideOnAGlobalPayoutGetsItsOwnNetworkWallet(): void
    {
        $writes = LegacyMigration::writes([
            $this->row('SUAWAVE_PAYOUT', self::BSC, null, null),
            $this->row('SUAWAVE_TICKER', 'erc20/usdt', null, null),
            $this->row('SUAWAVE_TICKER', 'bep20/usdt', 1, 2),
            $this->row('SUAWAVE_TICKER', 'erc20/usdc', 1, 3),
        ], true);

        $this->assertSame([
            ['SUAWAVE_WALLET_ETH', self::BSC, 0, 0],
            ['SUAWAVE_WALLET_BSC', self::BSC, 1, 2],
            ['SUAWAVE_WALLET_ETH', '', 1, 2],
        ], $writes);
    }

    public function testPayoutOnlyAndTickerOnlyOverridesResolveThroughGroupAndGlobal(): void
    {
        $writes = LegacyMigration::writes([
            $this->row('SUAWAVE_TICKER', 'bep20/usdt', null, null),
            $this->row('SUAWAVE_PAYOUT', self::BSC, 3, null),
            $this->row('SUAWAVE_TICKER', 'erc20/usdt', 3, 5),
            $this->row('SUAWAVE_PAYOUT', self::TRON_A, 3, 6),
            $this->row('SUAWAVE_TICKER', 'trc20/usdt', 3, 6),
            $this->row('SUAWAVE_PAYOUT', 'Tnotanaddress', 3, 7),
        ], true);

        $this->assertSame([
            ['SUAWAVE_WALLET_BSC', self::BSC, 3, 0],
            ['SUAWAVE_WALLET_BSC', '', 3, 5],
            ['SUAWAVE_WALLET_ETH', self::BSC, 3, 5],
            ['SUAWAVE_WALLET_TRON', self::TRON_A, 3, 6],
            ['SUAWAVE_WALLET_BSC', '', 3, 6],
            ['SUAWAVE_WALLET_BSC', '', 3, 7],
        ], $writes);
    }

    public function testTickerIsInheritedFromTheGroupThenTheGlobalScope(): void
    {
        $writes = LegacyMigration::writes([
            $this->row('SUAWAVE_TICKER', 'erc20/usdt', null, null),
            $this->row('SUAWAVE_TICKER', 'bep20/usdt', 4, null),
            $this->row('SUAWAVE_PAYOUT', self::BSC, 4, 7),
            $this->row('SUAWAVE_PAYOUT', self::BSC, 5, 8),
        ], true);

        $this->assertSame([
            ['SUAWAVE_WALLET_BSC', self::BSC, 4, 7],
            ['SUAWAVE_WALLET_ETH', self::BSC, 5, 8],
        ], $writes);
    }

    public function testExistingWalletInTheSameScopeInvalidOrEmptyPayoutIsNotOverwritten(): void
    {
        $writes = LegacyMigration::writes([
            $this->row('SUAWAVE_PAYOUT', self::TRON_A, 1, 2),
            $this->row('SUAWAVE_WALLET_TRON', self::TRON_B, 1, 2),
            $this->row('SUAWAVE_PAYOUT', self::TRON_A, 1, 3),
            $this->row('SUAWAVE_WALLET_TRON', self::TRON_B, null, null),
            $this->row('SUAWAVE_PAYOUT', 'Tnotanaddress', 1, 4),
            $this->row('SUAWAVE_PAYOUT', '', 1, 5),
            $this->row('SUAWAVE_PAYOUT', self::TRON_A, 1, 6),
            $this->row('SUAWAVE_TICKER', 'sol/usdt', 1, 6),
            $this->row('SUAWAVE_PAYOUT', '0xd633124153B8a87ce7eb583841da8f696f1a001d', 1, 9),
            $this->row('SUAWAVE_TICKER', 'bep20/usdt', 1, 9),
        ], true);

        $this->assertSame([['SUAWAVE_WALLET_TRON', self::TRON_A, 1, 3]], $writes);
    }

    public function testShopPayoutEqualToAGlobalPayoutShadowedByAnExistingWalletIsWrittenForTheShop(): void
    {
        $writes = LegacyMigration::writes([
            $this->row('SUAWAVE_PAYOUT', self::TRON_A, null, null),
            $this->row('SUAWAVE_WALLET_TRON', self::TRON_B, null, null),
            $this->row('SUAWAVE_PAYOUT', self::TRON_A, 1, 2),
            $this->row('SUAWAVE_PAYOUT', self::TRON_B, 1, 3),
        ], true);

        $this->assertSame([['SUAWAVE_WALLET_TRON', self::TRON_A, 1, 2]], $writes);
    }

    public function testGroupPayoutEqualToAShadowedGlobalPayoutIsWrittenAndItsShopsInheritIt(): void
    {
        $writes = LegacyMigration::writes([
            $this->row('SUAWAVE_PAYOUT', self::TRON_A, null, null),
            $this->row('SUAWAVE_WALLET_TRON', self::TRON_B, null, null),
            $this->row('SUAWAVE_PAYOUT', self::TRON_A, 2, null),
            $this->row('SUAWAVE_PAYOUT', self::TRON_A, 2, 5),
            $this->row('SUAWAVE_PAYOUT', self::TRON_B, 2, 6),
        ], true);

        $this->assertSame([
            ['SUAWAVE_WALLET_TRON', self::TRON_A, 2, 0],
            ['SUAWAVE_WALLET_TRON', self::TRON_B, 2, 6],
        ], $writes);
    }

    public function testExistingGroupWalletIsOverriddenOnlyForTheShopThatHadItsOwnPayout(): void
    {
        $writes = LegacyMigration::writes([
            $this->row('SUAWAVE_PAYOUT', self::TRON_A, null, null),
            $this->row('SUAWAVE_WALLET_TRON', self::TRON_B, 3, null),
            $this->row('SUAWAVE_PAYOUT', self::TRON_A, 3, 4),
        ], true);

        $this->assertSame([
            ['SUAWAVE_WALLET_TRON', self::TRON_A, 0, 0],
            ['SUAWAVE_WALLET_TRON', self::TRON_A, 3, 4],
        ], $writes);
    }

    public function testExistingWalletsOfOtherNetworksAreNeverBlanked(): void
    {
        $writes = LegacyMigration::writes([
            $this->row('SUAWAVE_PAYOUT', self::TRON_A, null, null),
            $this->row('SUAWAVE_WALLET_BSC', self::BSC, null, null),
            $this->row('SUAWAVE_WALLET_ETH', self::BSC, null, null),
            $this->row('SUAWAVE_PAYOUT', '0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAed', 1, 2),
            $this->row('SUAWAVE_TICKER', 'bep20/usdt', 1, 2),
            $this->row('SUAWAVE_PAYOUT', 'Tnotanaddress', 1, 3),
        ], true);

        $this->assertSame([
            ['SUAWAVE_WALLET_TRON', self::TRON_A, 0, 0],
            ['SUAWAVE_WALLET_TRON', '', 1, 2],
            ['SUAWAVE_WALLET_BSC', '0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAed', 1, 2],
            ['SUAWAVE_WALLET_TRON', '', 1, 3],
        ], $writes);
    }

    public function testShopEqualToItsMigratedParentNeedsNoRow(): void
    {
        $writes = LegacyMigration::writes([
            $this->row('SUAWAVE_PAYOUT', self::TRON_A, null, null),
            $this->row('SUAWAVE_PAYOUT', self::TRON_A, 1, 2),
            $this->row('SUAWAVE_TICKER', 'TRC20/USDT', 1, 3),
        ], true);

        $this->assertSame([['SUAWAVE_WALLET_TRON', self::TRON_A, 0, 0]], $writes);
    }

    public function testWithoutMultishopOnlyTheGlobalRowCounts(): void
    {
        $writes = LegacyMigration::writes([
            $this->row('SUAWAVE_PAYOUT', self::TRON_A, null, null),
            $this->row('SUAWAVE_PAYOUT', self::TRON_B, 1, 1),
            $this->row('SUAWAVE_WALLET_TRON', self::TRON_B, 1, 1),
        ], false);

        $this->assertSame([['SUAWAVE_WALLET_TRON', self::TRON_A, 0, 0]], $writes);
        $this->assertSame(['SUAWAVE_PAYOUT', 'SUAWAVE_TICKER', 'SUAWAVE_WALLET_TRON', 'SUAWAVE_WALLET_BSC', 'SUAWAVE_WALLET_ETH'], LegacyMigration::names());
    }

    public function testRuntimeMigratesEveryScopeBeforeDeletingTheLegacyKeys(): void
    {
        $result = $this->runtime(true);

        $this->assertStringStartsWith("SELECT `name`, `value`, `id_shop_group`, `id_shop` FROM `ps_configuration` WHERE `name` IN ('SUAWAVE_PAYOUT', 'SUAWAVE_TICKER', 'SUAWAVE_WALLET_TRON'", $result['query']);
        $this->assertSame([
            ['global', 'SUAWAVE_WALLET_TRON', self::TRON_A],
            ['scoped', 'SUAWAVE_WALLET_TRON', self::TRON_B, 1, 2],
            ['scoped', 'SUAWAVE_WALLET_TRON', '', 1, 3],
            ['scoped', 'SUAWAVE_WALLET_BSC', self::BSC, 1, 3],
            ['delete', 'SUAWAVE_API_URL'],
            ['delete', 'SUAWAVE_TICKER'],
            ['delete', 'SUAWAVE_PAYOUT'],
            ['delete', 'SUAWAVE_CURRENCY'],
            ['delete', 'SUAWAVE_PUBKEY_CHECKED'],
            ['delete', 'SUAWAVE_TEST_PUBKEY_CHECKED'],
        ], $result['calls']);
    }

    public function testRuntimeWithoutMultishopWritesOnlyTheGlobalWallet(): void
    {
        $result = $this->runtime(false);

        $this->assertSame([['global', 'SUAWAVE_WALLET_TRON', self::TRON_A]], array_slice($result['calls'], 0, 1));
        $this->assertSame('delete', $result['calls'][1][0]);
    }

    private function row(string $name, string $value, ?int $group, ?int $shop): array
    {
        return ['name' => $name, 'value' => $value, 'id_shop_group' => $group === null ? null : (string) $group, 'id_shop' => $shop === null ? null : (string) $shop];
    }

    private function runtime(bool $multishop): array
    {
        $rows = [
            $this->row('SUAWAVE_PAYOUT', self::TRON_A, null, null),
            $this->row('SUAWAVE_PAYOUT', self::TRON_B, 1, 2),
            $this->row('SUAWAVE_PAYOUT', self::BSC, 1, 3),
            $this->row('SUAWAVE_TICKER', 'bep20/usdt', 1, 3),
        ];
        $script = <<<'PHP'
$GLOBALS['rows'] = json_decode($argv[2], true);
$GLOBALS['multishop'] = $argv[3] === '1';
$GLOBALS['calls'] = [];
define('_DB_PREFIX_', 'ps_');
function pSQL($value) { return addslashes((string) $value); }
class Shop { public static function isFeatureActive() { return $GLOBALS['multishop']; } }
class Db {
    public static function getInstance() { return new self(); }
    public function executeS($sql, $array = true, $cache = true) { $GLOBALS['query'] = $sql; return $GLOBALS['rows']; }
}
class Configuration {
    public static function get($name) { return false; }
    public static function updateGlobalValue($name, $value) { $GLOBALS['calls'][] = ['global', $name, $value]; return true; }
    public static function updateValue($name, $value, $html = false, $group = null, $shop = null) { $GLOBALS['calls'][] = ['scoped', $name, $value, $group, $shop]; return true; }
    public static function deleteByName($name) { $GLOBALS['calls'][] = ['delete', $name]; return true; }
}
require $argv[1] . '/suawave/src/autoload.php';
\Suawave\PrestashopRuntime::migrateLegacy();
echo json_encode(['query' => $GLOBALS['query'], 'calls' => $GLOBALS['calls']]);
PHP;
        $process = proc_open([PHP_BINARY, '-r', $script, '--', dirname(__DIR__), json_encode($rows), $multishop ? '1' : '0'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $result = json_decode((string) $output, true);
        $this->assertIsArray($result, $output . $errors);
        return $result;
    }
}
