<?php

declare(strict_types=1);

namespace Suawave\Payment\Test\Unit;

use Suawave\Payment\Model\DatabaseKeyStore;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\TestCase;

final class KeyTableConnection
{
    public array $rows = [];
    public array $queries = [];

    public function quoteIdentifier(string $name): string
    {
        return '`' . $name . '`';
    }

    public function fetchRow(string $sql, array $bind)
    {
        $this->queries[] = $sql;
        $row = $this->rows[$bind[0]] ?? null;
        return $row === null ? false : ['pinned_key' => $row['pinned_key'], 'candidate_key' => $row['candidate_key']];
    }

    public function query(string $sql, array $bind): FakeStatement
    {
        $this->queries[] = $sql;
        if (str_starts_with($sql, 'INSERT IGNORE')) {
            if (isset($this->rows[$bind[0]])) {
                return new FakeStatement(0);
            }
            $this->rows[$bind[0]] = ['pinned_key' => null, 'candidate_key' => null, 'refresh_claimed_at' => 0];
            return new FakeStatement(1);
        }
        if (str_contains($sql, 'SET refresh_claimed_at = ? WHERE mode = ? AND refresh_claimed_at <= ?')) {
            [$now, $mode, $limit] = $bind;
            if (!isset($this->rows[$mode]) || $this->rows[$mode]['refresh_claimed_at'] > $limit) {
                return new FakeStatement(0);
            }
            $this->rows[$mode]['refresh_claimed_at'] = $now;
            return new FakeStatement(1);
        }
        if (str_contains($sql, 'SET candidate_key = ? WHERE mode = ?')) {
            $this->rows[$bind[1]]['candidate_key'] = $bind[0];
            return new FakeStatement(1);
        }
        if (str_contains($sql, 'ON DUPLICATE KEY UPDATE pinned_key = ?, candidate_key = NULL')) {
            $this->rows[$bind[0]] = [
                'pinned_key' => $bind[2],
                'candidate_key' => null,
                'refresh_claimed_at' => $this->rows[$bind[0]]['refresh_claimed_at'] ?? 0,
            ];
            return new FakeStatement(1);
        }
        throw new \LogicException('unexpected SQL: ' . $sql);
    }
}

final class KeyTableResource extends ResourceConnection
{
    public function __construct(private KeyTableConnection $connection)
    {
    }

    public function getConnection()
    {
        return $this->connection;
    }

    public function getTableName(string $name): string
    {
        return 'prefix_' . $name;
    }
}

final class DatabaseKeyStoreTest extends TestCase
{
    public function testRefreshSlotIsClaimedWithOneConditionalUpdate(): void
    {
        $connection = new KeyTableConnection();
        $store = new DatabaseKeyStore(new KeyTableResource($connection));
        self::assertTrue($store->claimRefresh('live', 1000, 300));
        self::assertFalse($store->claimRefresh('live', 1001, 300));
        self::assertFalse($store->claimRefresh('live', 1299, 300));
        self::assertTrue($store->claimRefresh('test', 1001, 300));
        self::assertTrue($store->claimRefresh('live', 1300, 300));
        self::assertStringContainsString('INSERT IGNORE INTO `prefix_suawave_callback_key`', $connection->queries[0]);
        self::assertStringContainsString(
            'UPDATE `prefix_suawave_callback_key` SET refresh_claimed_at = ? WHERE mode = ? AND refresh_claimed_at <= ?',
            $connection->queries[1]
        );
    }

    public function testPinnedAndCandidateKeysRoundTrip(): void
    {
        $connection = new KeyTableConnection();
        $store = new DatabaseKeyStore(new KeyTableResource($connection));
        self::assertSame([], $store->read('live'));
        $store->promote('live', 'PEM-A');
        self::assertSame(['pinned' => 'PEM-A', 'candidate' => ''], $store->read('live'));
        $store->saveCandidate('live', 'PEM-B');
        self::assertSame(['pinned' => 'PEM-A', 'candidate' => 'PEM-B'], $store->read('live'));
        $store->promote('live', 'PEM-B');
        self::assertSame(['pinned' => 'PEM-B', 'candidate' => ''], $store->read('live'));
        self::assertSame([], $store->read('test'));
    }

    public function testKeyTableIsDeclaredInTheSchemaAndWhitelist(): void
    {
        $module = dirname(__DIR__, 2);
        $schema = simplexml_load_file($module . '/etc/db_schema.xml');
        $columns = array_map('strval', $schema->xpath('//table[@name="suawave_callback_key"]/column/@name'));
        self::assertSame(['mode', 'pinned_key', 'candidate_key', 'refresh_claimed_at'], $columns);
        $whitelist = json_decode((string) file_get_contents($module . '/etc/db_schema_whitelist.json'), true);
        self::assertSame(array_fill_keys($columns, true), $whitelist['suawave_callback_key']['column']);
    }
}
