<?php

declare(strict_types=1);

namespace Suawave;

final class RefreshSlot
{
    public function __construct(
        private readonly SqlConnection $db,
        private readonly string $prefix
    ) {
    }

    public function claim(string $name, int $now, int $window): bool
    {
        $table = '`' . $this->prefix . 'suawave_slot`';
        $quoted = "'" . $this->db->escape($name) . "'";
        $this->db->execute('INSERT IGNORE INTO ' . $table . ' (`name`, `claimed_at`, `claims`) VALUES (' . $quoted . ', ' . $now . ', 1)');
        if ($this->db->affectedRows() === 1) {
            return true;
        }
        $this->db->execute(
            'UPDATE ' . $table . ' SET `claimed_at` = ' . $now . ', `claims` = `claims` + 1 WHERE `name` = ' . $quoted
            . ' AND `claimed_at` <= ' . ($now - $window)
        );
        return $this->db->affectedRows() === 1;
    }

    public function claimedAt(string $name): ?int
    {
        $row = $this->db->fetchFirstRow(
            'SELECT `claimed_at` FROM `' . $this->prefix . "suawave_slot` WHERE `name` = '" . $this->db->escape($name) . "'"
        );
        return $row === null ? null : (int) $row['claimed_at'];
    }
}
