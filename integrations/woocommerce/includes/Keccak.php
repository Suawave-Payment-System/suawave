<?php

declare(strict_types=1);

namespace Suawave;

if (!defined('ABSPATH')) {
    exit;
}

final class Keccak
{
    private const RATE_BYTES = 136;

    private const ROTATIONS = [
        0, 1, 62, 28, 27,
        36, 44, 6, 55, 20,
        3, 10, 43, 25, 39,
        41, 45, 15, 21, 8,
        18, 2, 61, 56, 14,
    ];

    private const ROUND_CONSTANTS = [
        [0x00000000, 0x00000001], [0x00000000, 0x00008082], [0x80000000, 0x0000808A], [0x80000000, 0x80008000],
        [0x00000000, 0x0000808B], [0x00000000, 0x80000001], [0x80000000, 0x80008081], [0x80000000, 0x00008009],
        [0x00000000, 0x0000008A], [0x00000000, 0x00000088], [0x00000000, 0x80008009], [0x00000000, 0x8000000A],
        [0x00000000, 0x8000808B], [0x80000000, 0x0000008B], [0x80000000, 0x00008089], [0x80000000, 0x00008003],
        [0x80000000, 0x00008002], [0x80000000, 0x00000080], [0x00000000, 0x0000800A], [0x80000000, 0x8000000A],
        [0x80000000, 0x80008081], [0x80000000, 0x00008080], [0x00000000, 0x80000001], [0x80000000, 0x80008008],
    ];

    public static function hash256(string $message): string
    {
        $padded = $message . "\x01";
        $padded .= str_repeat("\x00", (self::RATE_BYTES - strlen($padded) % self::RATE_BYTES) % self::RATE_BYTES);
        $padded[strlen($padded) - 1] = chr(ord($padded[strlen($padded) - 1]) | 0x80);
        $state = array_fill(0, 25, 0);
        foreach (str_split($padded, self::RATE_BYTES) as $block) {
            foreach (array_values(unpack('P17', $block)) as $index => $lane) {
                $state[$index] ^= $lane;
            }
            $state = self::permute($state);
        }
        $digest = '';
        for ($index = 0; $index < 4; $index++) {
            $digest .= pack('P', $state[$index]);
        }
        return bin2hex($digest);
    }

    private static function permute(array $a): array
    {
        foreach (self::ROUND_CONSTANTS as [$high, $low]) {
            $c = [];
            for ($x = 0; $x < 5; $x++) {
                $c[$x] = $a[$x] ^ $a[$x + 5] ^ $a[$x + 10] ^ $a[$x + 15] ^ $a[$x + 20];
            }
            for ($x = 0; $x < 5; $x++) {
                $d = $c[($x + 4) % 5] ^ self::rotate($c[($x + 1) % 5], 1);
                for ($y = 0; $y < 25; $y += 5) {
                    $a[$x + $y] ^= $d;
                }
            }
            $b = array_fill(0, 25, 0);
            for ($x = 0; $x < 5; $x++) {
                for ($y = 0; $y < 5; $y++) {
                    $b[$y + 5 * ((2 * $x + 3 * $y) % 5)] = self::rotate($a[$x + 5 * $y], self::ROTATIONS[$x + 5 * $y]);
                }
            }
            for ($y = 0; $y < 25; $y += 5) {
                for ($x = 0; $x < 5; $x++) {
                    $a[$x + $y] = $b[$x + $y] ^ (~$b[($x + 1) % 5 + $y] & $b[($x + 2) % 5 + $y]);
                }
            }
            $a[0] ^= ($high << 32) | $low;
        }
        return $a;
    }

    private static function rotate(int $value, int $bits): int
    {
        if ($bits === 0) {
            return $value;
        }
        return ($value << $bits) | (($value >> (64 - $bits)) & ~(-1 << $bits));
    }
}
