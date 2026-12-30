<?php

declare(strict_types=1);

namespace Suawave;

final class Schema
{
    public const VERSION = '3';
    public const MARKER = 'payment_suawave_schema';

    private const PAYMENT_COLUMNS = [
        'deposit_states' => 'MEDIUMTEXT NULL',
        'expires_at' => 'INT UNSIGNED NULL DEFAULT NULL',
        'expiry_noted_at' => 'INT UNSIGNED NULL DEFAULT NULL',
        'quote' => 'VARCHAR(64) NOT NULL DEFAULT ""',
        'callback_origin' => 'VARCHAR(255) NOT NULL DEFAULT ""',
    ];

    private const PAYMENT_INDEXES = [
        'expires_at' => '`expires_at`',
    ];

    public function __construct(
        private readonly object $db,
        private readonly string $prefix
    ) {
    }

    public function install(): void
    {
        $this->db->query(
            'CREATE TABLE IF NOT EXISTS `' . $this->prefix . 'suawave_payment` ('
            . '`payment_id` INT(11) NOT NULL AUTO_INCREMENT, '
            . '`order_id` INT(11) NOT NULL, '
            . '`nonce` VARCHAR(64) NOT NULL, '
            . '`ticker` VARCHAR(64) NOT NULL, '
            . '`address_in` VARCHAR(128) NOT NULL, '
            . '`payout_address` VARCHAR(128) NOT NULL, '
            . '`amount` VARCHAR(100) NOT NULL, '
            . '`minimum` VARCHAR(100) NOT NULL, '
            . '`received` VARCHAR(100) NOT NULL DEFAULT "0", '
            . '`status` VARCHAR(16) NOT NULL DEFAULT "awaiting", '
            . '`expires_at` INT UNSIGNED NULL DEFAULT NULL, '
            . '`expiry_noted_at` INT UNSIGNED NULL DEFAULT NULL, '
            . '`quote` VARCHAR(64) NOT NULL DEFAULT "", '
            . '`callback_origin` VARCHAR(255) NOT NULL DEFAULT "", '
            . '`deposit_states` MEDIUMTEXT NULL, '
            . '`date_added` DATETIME NOT NULL, '
            . 'PRIMARY KEY (`payment_id`), '
            . 'UNIQUE KEY `address_in` (`address_in`), '
            . 'KEY `order_id` (`order_id`), '
            . 'KEY `expires_at` (`expires_at`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin'
        );
        $this->db->query(
            'CREATE TABLE IF NOT EXISTS `' . $this->prefix . 'suawave_event` ('
            . '`uuid` VARCHAR(64) NOT NULL, '
            . '`address_in` VARCHAR(128) NOT NULL, '
            . '`date_added` DATETIME NOT NULL, '
            . 'PRIMARY KEY (`uuid`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin'
        );
        $this->upgrade();
    }

    public function ensureCurrent(mixed $marker): bool
    {
        if ($marker === self::VERSION) {
            return false;
        }
        $this->install();
        $setting = '`' . $this->prefix . 'setting`';
        $where = '`store_id` = 0 AND `code` = "payment_suawave" AND `key` = "' . self::MARKER . '"';
        $this->db->query('DELETE FROM ' . $setting . ' WHERE ' . $where);
        $this->db->query(
            'INSERT INTO ' . $setting . ' SET `store_id` = 0, `code` = "payment_suawave", `key` = "' . self::MARKER . '", '
            . '`value` = "' . self::VERSION . '", `serialized` = 0'
        );
        return true;
    }

    private function createKeyTable(): void
    {
        $this->db->query(
            'CREATE TABLE IF NOT EXISTS `' . $this->prefix . 'suawave_key` ('
            . '`name` VARCHAR(32) NOT NULL, '
            . '`value` TEXT NOT NULL, '
            . 'PRIMARY KEY (`name`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin'
        );
    }

    public function upgrade(): void
    {
        $this->createKeyTable();
        $table = $this->prefix . 'suawave_payment';
        foreach (self::PAYMENT_COLUMNS as $column => $definition) {
            if (!$this->exists('COLUMNS', 'COLUMN_NAME', $table, $column)) {
                $this->db->query('ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $definition);
                if ($column === 'callback_origin') {
                    $this->backfillLegacyOrigin($table);
                }
            }
        }
        foreach (self::PAYMENT_INDEXES as $index => $columns) {
            if (!$this->exists('STATISTICS', 'INDEX_NAME', $table, $index)) {
                $this->db->query('ALTER TABLE `' . $table . '` ADD KEY `' . $index . '` (' . $columns . ')');
            }
        }
    }

    private function backfillLegacyOrigin(string $table): void
    {
        $this->db->query(
            'UPDATE `' . $table . '` SET `callback_origin` = TRIM(TRAILING "/" FROM IFNULL((SELECT `value` FROM `' . $this->prefix . 'setting` '
            . 'WHERE `store_id` = 0 AND `code` = "payment_suawave" AND `key` = "payment_suawave_external_origin" LIMIT 1), "")) '
            . 'WHERE `callback_origin` = ""'
        );
    }

    private function exists(string $view, string $nameColumn, string $table, string $name): bool
    {
        $result = $this->db->query(
            'SELECT COUNT(*) AS `found` FROM `information_schema`.`' . $view . '` WHERE `TABLE_SCHEMA` = DATABASE() '
            . 'AND `TABLE_NAME` = "' . $this->db->escape($table) . '" AND `' . $nameColumn . '` = "' . $this->db->escape($name) . '"'
        );
        return (int) ($result->row['found'] ?? 0) > 0;
    }
}
