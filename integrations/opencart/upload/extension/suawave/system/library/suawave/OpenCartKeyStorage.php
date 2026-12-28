<?php

declare(strict_types=1);

namespace Suawave;

final class OpenCartKeyStorage implements KeyStorage
{
    public function __construct(
        private readonly object $db,
        private readonly string $prefix
    ) {
    }

    public function load(string $name): array
    {
        $result = $this->db->query('SELECT `value` FROM `' . $this->table() . '` WHERE `name` = "' . $this->db->escape($name) . '"');
        if ($result->num_rows === 0) {
            return [];
        }
        $state = json_decode((string) $result->row['value'], true);
        return is_array($state) ? $state : [];
    }

    public function save(string $name, array $state): void
    {
        $value = $this->db->escape((string) json_encode($state));
        $this->db->query(
            'INSERT INTO `' . $this->table() . '` SET `name` = "' . $this->db->escape($name) . '", `value` = "' . $value . '" '
            . 'ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)'
        );
    }

    public function claim(string $name, int $now, int $window): bool
    {
        $escaped = $this->db->escape($name);
        $stamp = $now . ':' . bin2hex(random_bytes(4));
        $this->db->query('INSERT IGNORE INTO `' . $this->table() . '` SET `name` = "' . $escaped . '", `value` = "' . $stamp . '"');
        if ($this->db->countAffected() === 1) {
            return true;
        }
        $this->db->query(
            'UPDATE `' . $this->table() . '` SET `value` = "' . $stamp . '" WHERE `name` = "' . $escaped . '" '
            . 'AND CAST(SUBSTRING_INDEX(`value`, ":", 1) AS UNSIGNED) <= ' . ($now - $window)
        );
        return $this->db->countAffected() === 1;
    }

    public function claimedAt(string $name): ?int
    {
        $result = $this->db->query('SELECT `value` FROM `' . $this->table() . '` WHERE `name` = "' . $this->db->escape($name) . '"');
        if ($result->num_rows === 0) {
            return null;
        }
        $stamp = strtok((string) $result->row['value'], ':');
        return $stamp !== false && ctype_digit($stamp) ? (int) $stamp : null;
    }

    private function table(): string
    {
        return $this->prefix . 'suawave_key';
    }
}
