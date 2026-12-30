<?php

declare(strict_types=1);

namespace Suawave;

final class Schema
{
    public const VERSION = '6';

    private const COLUMNS = [
        'expires_at' => 'ADD COLUMN `expires_at` INT UNSIGNED NULL DEFAULT NULL AFTER `status`, ADD KEY `expires_at` (`expires_at`)',
        'quote' => "ADD COLUMN `quote` VARCHAR(64) NOT NULL DEFAULT '' AFTER `expires_at`",
        'callback_origin' => "ADD COLUMN `callback_origin` VARCHAR(255) NOT NULL DEFAULT '' AFTER `quote`",
        'deposit_states' => 'ADD COLUMN `deposit_states` MEDIUMTEXT NULL',
    ];

    public function __construct(
        private readonly SqlConnection $db,
        private readonly string $prefix
    ) {
    }

    public function install(): void
    {
        $engine = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
        $this->db->execute(
            'CREATE TABLE IF NOT EXISTS `' . $this->prefix . 'suawave_payment` ('
            . '`id_payment` INT UNSIGNED NOT NULL AUTO_INCREMENT, '
            . '`id_cart` INT UNSIGNED NOT NULL, '
            . '`id_order` INT UNSIGNED NOT NULL DEFAULT 0, '
            . '`nonce` VARCHAR(64) NOT NULL, '
            . '`ticker` VARCHAR(32) NOT NULL, '
            . '`address_in` VARCHAR(128) NOT NULL, '
            . '`payout_address` VARCHAR(128) NOT NULL, '
            . '`amount` VARCHAR(64) NOT NULL, '
            . '`minimum` VARCHAR(64) NOT NULL, '
            . "`received` VARCHAR(64) NOT NULL DEFAULT '0', "
            . '`status` VARCHAR(16) NOT NULL, '
            . '`expires_at` INT UNSIGNED NULL DEFAULT NULL, '
            . "`quote` VARCHAR(64) NOT NULL DEFAULT '', "
            . "`callback_origin` VARCHAR(255) NOT NULL DEFAULT '', "
            . '`deposit_states` MEDIUMTEXT NULL, '
            . '`date_add` DATETIME NOT NULL, '
            . 'PRIMARY KEY (`id_payment`), '
            . 'UNIQUE KEY `address_in` (`address_in`), '
            . 'KEY `id_cart` (`id_cart`), '
            . 'KEY `id_order` (`id_order`), '
            . 'KEY `expires_at` (`expires_at`)'
            . ') ' . $engine
        );
        $this->db->execute(
            'CREATE TABLE IF NOT EXISTS `' . $this->prefix . 'suawave_event` ('
            . '`uuid` VARCHAR(64) NOT NULL, '
            . '`address_in` VARCHAR(128) NOT NULL, '
            . '`date_add` DATETIME NOT NULL, '
            . 'PRIMARY KEY (`uuid`)'
            . ') ' . $engine
        );
        $this->upgrade();
    }

    public function upgrade(): int
    {
        $added = 0;
        if (!$this->hasTable('suawave_payment')) {
            return $added;
        }
        $this->createSlotTable();
        foreach (self::COLUMNS as $column => $change) {
            if ($this->hasColumn('suawave_payment', $column)) {
                continue;
            }
            $this->db->execute('ALTER TABLE `' . $this->prefix . 'suawave_payment` ' . $change);
            $added++;
        }
        return $added;
    }

    private function createSlotTable(): void
    {
        $this->db->execute(
            'CREATE TABLE IF NOT EXISTS `' . $this->prefix . 'suawave_slot` ('
            . '`name` VARCHAR(32) NOT NULL, '
            . '`claimed_at` INT UNSIGNED NOT NULL DEFAULT 0, '
            . '`claims` INT UNSIGNED NOT NULL DEFAULT 0, '
            . 'PRIMARY KEY (`name`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    }

    private function hasTable(string $table): bool
    {
        $row = $this->db->fetchFirstRow(
            'SELECT COUNT(*) AS `found` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE()'
            . " AND `TABLE_NAME` = '" . $this->db->escape($this->prefix . $table) . "'"
        );
        return $row !== null && (int) $row['found'] > 0;
    }

    private function hasColumn(string $table, string $column): bool
    {
        $row = $this->db->fetchFirstRow(
            'SELECT COUNT(*) AS `found` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE()'
            . " AND `TABLE_NAME` = '" . $this->db->escape($this->prefix . $table) . "'"
            . " AND `COLUMN_NAME` = '" . $this->db->escape($column) . "'"
        );
        return $row !== null && (int) $row['found'] > 0;
    }
}
