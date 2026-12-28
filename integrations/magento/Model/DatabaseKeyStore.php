<?php

declare(strict_types=1);

namespace Suawave\Payment\Model;

use Suawave\Payment\Core\CallbackKeyStoreInterface;
use Magento\Framework\App\ResourceConnection;

class DatabaseKeyStore implements CallbackKeyStoreInterface
{
    private const TABLE = 'suawave_callback_key';

    public function __construct(
        private readonly ResourceConnection $resource
    ) {
    }

    public function read(string $mode): array
    {
        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow(
            'SELECT pinned_key, candidate_key FROM ' . $this->table() . ' WHERE mode = ?',
            [$mode]
        );
        if (!is_array($row)) {
            return [];
        }
        return ['pinned' => (string) ($row['pinned_key'] ?? ''), 'candidate' => (string) ($row['candidate_key'] ?? '')];
    }

    public function claimRefresh(string $mode, int $now, int $cooldownSeconds): bool
    {
        $connection = $this->resource->getConnection();
        $connection->query(
            'INSERT IGNORE INTO ' . $this->table() . ' (mode, refresh_claimed_at) VALUES (?, 0)',
            [$mode]
        );
        $statement = $connection->query(
            'UPDATE ' . $this->table() . ' SET refresh_claimed_at = ? WHERE mode = ? AND refresh_claimed_at <= ?',
            [$now, $mode, $now - $cooldownSeconds]
        );
        return $statement->rowCount() === 1;
    }

    public function saveCandidate(string $mode, string $pem): void
    {
        $this->resource->getConnection()->query(
            'UPDATE ' . $this->table() . ' SET candidate_key = ? WHERE mode = ?',
            [$pem, $mode]
        );
    }

    public function promote(string $mode, string $pem): void
    {
        $this->resource->getConnection()->query(
            'INSERT INTO ' . $this->table() . ' (mode, pinned_key, candidate_key, refresh_claimed_at)'
            . ' VALUES (?, ?, NULL, 0) ON DUPLICATE KEY UPDATE pinned_key = ?, candidate_key = NULL',
            [$mode, $pem, $pem]
        );
    }

    private function table(): string
    {
        $connection = $this->resource->getConnection();
        return $connection->quoteIdentifier($this->resource->getTableName(self::TABLE));
    }
}
