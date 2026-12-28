<?php

declare(strict_types=1);

namespace Suawave;

if (!defined('ABSPATH')) {
    exit;
}

final class WpRefreshSlot
{
    public function __construct(private object $db)
    {
    }

    public function claim(string $name, int $now, int $window): bool
    {
        $inserted = $this->db->query($this->db->prepare(
            "INSERT IGNORE INTO {$this->db->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $name,
            (string) $now
        ));
        if ($inserted === 1) {
            return true;
        }
        $updated = $this->db->query($this->db->prepare(
            "UPDATE {$this->db->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) <= %d",
            (string) $now,
            $name,
            $now - $window
        ));
        return $updated === 1;
    }

    public function claimedAt(string $name): ?int
    {
        $value = $this->db->get_var($this->db->prepare(
            "SELECT option_value FROM {$this->db->options} WHERE option_name = %s",
            $name
        ));
        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }
}
