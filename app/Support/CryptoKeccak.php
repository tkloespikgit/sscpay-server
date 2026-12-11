<?php

namespace App\Support;

/**
 * Legacy Keccak-256 for Ethereum and TRON, using 64-bit lanes on this project's PHP runtime.
 *
 * @see https://keccak.team/keccak_specs_summary.html
 */
final class CryptoKeccak
{
    private const RATE = 136;

    /** Rotation offsets in lane order x + 5*y. */
    private const ROTATIONS = [
        0, 1, 62, 28, 27,
        36, 44, 6, 55, 20,
        3, 10, 43, 25, 39,
        41, 45, 15, 21, 8,
        18, 2, 61, 56, 14,
    ];

    /** Keccak round constants encoded in hex so bit 63 is preserved on PHP integers. */
    private const ROUND_CONSTANTS = [
        '0000000000000001', '0000000000008082', '800000000000808a', '8000000080008000',
        '000000000000808b', '0000000080000001', '8000000080008081', '8000000000008009',
        '000000000000008a', '0000000000000088', '0000000080008009', '000000008000000a',
        '000000008000808b', '800000000000008b', '8000000000008089', '8000000000008003',
        '8000000000008002', '8000000000000080', '000000000000800a', '800000008000000a',
        '8000000080008081', '8000000000008080', '0000000080000001', '8000000080008008',
    ];

    public static function hash256(string $message): string
    {
        $remaining = self::RATE - strlen($message) % self::RATE;
        $message .= $remaining === 1 ? "\x81" : "\x01".str_repeat("\0", $remaining - 2)."\x80";
        $state = array_fill(0, 25, 0);
        foreach (str_split($message, self::RATE) as $block) {
            foreach (unpack('P*', $block) as $position => $lane) {
                $state[$position - 1] ^= $lane;
            }
            self::permute($state);
        }

        return pack('P4', $state[0], $state[1], $state[2], $state[3]);
    }

    /** @param array<int, int> $state */
    private static function permute(array &$state): void
    {
        foreach (self::ROUND_CONSTANTS as $constant) {
            $parities = [];
            for ($x = 0; $x < 5; $x++) {
                $parities[$x] = $state[$x] ^ $state[$x + 5] ^ $state[$x + 10] ^ $state[$x + 15] ^ $state[$x + 20];
            }

            $rotated = [];
            for ($x = 0; $x < 5; $x++) {
                $delta = $parities[($x + 4) % 5] ^ self::rotateLeft($parities[($x + 1) % 5], 1);
                for ($y = 0; $y < 5; $y++) {
                    $position = $x + 5 * $y;
                    $destination = $y + 5 * ((2 * $x + 3 * $y) % 5);
                    $rotated[$destination] = self::rotateLeft($state[$position] ^ $delta, self::ROTATIONS[$position]);
                }
            }

            for ($row = 0; $row < 25; $row += 5) {
                for ($x = 0; $x < 5; $x++) {
                    $state[$row + $x] = $rotated[$row + $x] ^ ((~$rotated[$row + ($x + 1) % 5]) & $rotated[$row + ($x + 2) % 5]);
                }
            }
            $state[0] ^= unpack('J', hex2bin($constant))[1];
        }
    }

    private static function rotateLeft(int $value, int $distance): int
    {
        if ($distance === 0) {
            return $value;
        }

        return ($value << $distance) | (($value >> (64 - $distance)) & ~(-1 << $distance));
    }
}
