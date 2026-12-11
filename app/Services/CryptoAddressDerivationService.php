<?php

namespace App\Services;

use App\Support\CryptoChildPublicKey;
use App\Support\CryptoKeccak;
use App\Support\CryptoPublicKey;
use InvalidArgumentException;
use SensitiveParameter;

final class CryptoAddressDerivationService
{
    public function deriveAddress(string $network, #[SensitiveParameter] string $extendedPublicKey, int $index, string $referenceAddress): string
    {
        $point = CryptoChildPublicKey::derive(CryptoPublicKey::payload($extendedPublicKey), $index);

        return match ($network) {
            'bitcoin-mainnet', 'bitcoin-testnet', 'litecoin-mainnet', 'litecoin-testnet' => $this->utxoAddress($network, $point, $referenceAddress),
            'ethereum-mainnet', 'ethereum-sepolia' => $this->ethereumAddress($point),
            'tron-mainnet', 'tron-shasta' => CryptoPublicKey::base58Check("\x41".$this->accountId($point)),
            default => throw new InvalidArgumentException('Unsupported address network.'),
        };
    }

    private function accountId(string $point): string
    {
        return substr(CryptoKeccak::hash256(substr($point, 1)), -20);
    }

    private function ethereumAddress(string $point): string
    {
        $hex = bin2hex($this->accountId($point));
        $checksum = bin2hex(CryptoKeccak::hash256($hex));
        for ($i = 0; $i < 40; $i++) {
            if (hexdec($checksum[$i]) >= 8) {
                $hex[$i] = strtoupper($hex[$i]);
            }
        }

        return '0x'.$hex;
    }

    private function utxoAddress(string $network, string $point, string $referenceAddress): string
    {
        $compressed = chr(2 + (ord($point[64]) & 1)).substr($point, 1, 32);
        $hash = hash('ripemd160', hash('sha256', $compressed, true), true);
        if (str_starts_with($network, 'bitcoin-')) {
            $mainnet = $network === 'bitcoin-mainnet';
            $prefix = $mainnet ? 'bc' : 'tb';
            if (str_starts_with(strtolower($referenceAddress), $prefix.'1q')) {
                return $this->witnessAddress($prefix, $hash);
            }
            if (! preg_match($mainnet ? '/^1/' : '/^[mn]/', $referenceAddress)) {
                throw new InvalidArgumentException('Unsupported Bitcoin recovery address format for this network.');
            }

            return CryptoPublicKey::base58Check(($mainnet ? "\x00" : "\x6f").$hash);
        }

        return CryptoPublicKey::base58Check(($network === 'litecoin-mainnet' ? "\x30" : "\x6f").$hash);
    }

    /** BIP173 native P2WPKH, with a 20-byte witness program and Bech32 checksum. */
    private function witnessAddress(string $prefix, string $hash): string
    {
        $bits = '';
        foreach (str_split($hash) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $data = [0, ...array_map(bindec(...), str_split($bits, 5))];
        $characters = array_map(ord(...), str_split($prefix));
        $expanded = [
            ...array_map(fn (int $char): int => $char >> 5, $characters),
            0,
            ...array_map(fn (int $char): int => $char & 31, $characters),
        ];
        $generators = [0x3B6A57B2, 0x26508E6D, 0x1EA119FA, 0x3D4233DD, 0x2A1462B3];
        $checksum = 1;
        foreach ([...$expanded, ...$data, 0, 0, 0, 0, 0, 0] as $value) {
            $high = $checksum >> 25;
            $checksum = (($checksum & 0x1FFFFFF) << 5) ^ $value;
            foreach ($generators as $bit => $generator) {
                if ($high & (1 << $bit)) {
                    $checksum ^= $generator;
                }
            }
        }
        $checksum ^= 1;
        for ($shift = 25; $shift >= 0; $shift -= 5) {
            $data[] = ($checksum >> $shift) & 31;
        }
        $alphabet = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';

        return $prefix.'1'.implode('', array_map(fn (int $value): string => $alphabet[$value], $data));
    }
}
