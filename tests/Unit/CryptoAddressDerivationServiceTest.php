<?php

namespace Tests\Unit;

use App\Services\CryptoAddressDerivationService;
use App\Support\CryptoChildPublicKey;
use App\Support\CryptoKeccak;
use App\Support\CryptoPublicKey;
use Database\Factories\CryptoPublicAccountFactory;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CryptoAddressDerivationServiceTest extends TestCase
{
    private const BTC_REFERENCE = 'bc1qneyzrl8xlug9nuxw64sp8qv02p8xuas325508c';

    #[DataProvider('addresses')]
    public function test_derives_the_expected_child_address(string $network, string $key, string $reference, int $index, string $expected): void
    {
        $this->assertSame(
            $expected,
            (new CryptoAddressDerivationService)->deriveAddress($network, $key, $index, $reference),
        );
    }

    /**
     * The fixtures use the Tatum reference xpub and its tpub serialization. Derived independently
     * with @scure/bip32 (1.7.0), @scure/base (1.2.6) and @noble/hashes (1.8.0).
     *
     * @return array<string, array{string, string, string, int, string}>
     */
    public static function addresses(): array
    {
        $xpub = CryptoPublicAccountFactory::EXAMPLE_XPUB;
        $tpub = CryptoPublicAccountFactory::EXAMPLE_TPUB;
        $ethReference = '0x6D7abd9f164DB455E5AaBFB5A53307e8D5657555';
        $tronReference = 'TKx5h9DWZs5uAtZMwzWPJza5SyXLgHHKk7';

        return [
            'bitcoin native segwit' => ['bitcoin-mainnet', $xpub, self::BTC_REFERENCE, 2, 'bc1quk2cf8k3tc2g60m2gwhdxm5hefuh6afrk764zj'],
            'bitcoin testnet native segwit' => ['bitcoin-testnet', $tpub, 'tb1qneyzrl8xlug9nuxw64sp8qv02p8xuas3qj0uut', 2, 'tb1quk2cf8k3tc2g60m2gwhdxm5hefuh6afrucpxep'],
            'bitcoin legacy' => ['bitcoin-mainnet', $xpub, '1FRvBBXu6PFWUosPPd52a31VXpvPX9asu2', 2, '1MvvrdGV8ELBemeR1cMpcBCDVP1q7DA9WB'],
            'bitcoin testnet legacy' => ['bitcoin-testnet', $tpub, 'muwsUEcsuQgmFvM17C3QPxDpPpX6QHzv7E', 2, 'n2St9gMTwFmSRt82jBLCS6QYMNcY18CN47'],
            'litecoin' => ['litecoin-mainnet', $xpub, 'LZesSPqjB3VZjcZYZm4Kr45Fk3HfgnmQvN', 2, 'Lg9t7qaKCtaEuaLaBkM7tCFyhbP7GcKYPj'],
            'litecoin testnet' => ['litecoin-testnet', $tpub, 'muwsUEcsuQgmFvM17C3QPxDpPpX6QHzv7E', 2, 'n2St9gMTwFmSRt82jBLCS6QYMNcY18CN47'],
            'ethereum' => ['ethereum-mainnet', $xpub, $ethReference, 2, '0x2500AE5D55827090B0966F01925a17602CB1b431'],
            'ethereum sepolia' => ['ethereum-sepolia', $xpub, $ethReference, 1, '0xfBc28b67B816C295816A799D5b0447ABe700Fa69'],
            'tron' => ['tron-mainnet', $xpub, $tronReference, 2, 'TDLrpUrzByHafXweMh1hFjmqarLruC6EYn'],
            'tron shasta' => ['tron-shasta', $xpub, $tronReference, 1, 'TYvPfQCfirfsjQaMkorQCBDfpqGETkEruq'],
            'last public child' => ['bitcoin-mainnet', $xpub, self::BTC_REFERENCE, 2147483647, 'bc1qx28hw6ztlegnxm6qa934wga3ruyurhrqs5xk2w'],
        ];
    }

    #[DataProvider('bip32VectorTwo')]
    public function test_child_public_points_match_the_published_bip32_vector(string $parent, int $index, string $expected): void
    {
        $child = CryptoChildPublicKey::derive(CryptoPublicKey::payload($parent), $index);

        $this->assertSame($expected, bin2hex($child));
    }

    /**
     * BIP-0032 test vector 2. Expected SEC1 points are the uncompressed public keys from
     * the published child xpubs (https://bips.dev/32/#test-vector-2).
     *
     * @return array<string, array{string, int, string}>
     */
    public static function bip32VectorTwo(): array
    {
        return [
            'master / 0' => [
                'xpub661MyMwAqRbcFW31YEwpkMuc5THy2PSt5bDMsktWQcFF8syAmRUapSCGu8ED9W6oDMSgv6Zz8idoc4a6mr8BDzTJY47LJhkJ8UB7WEGuduB',
                0,
                '04fc9e5af0ac8d9b3cecfe2a888e2117ba3d089d8585886c9c826b6b22a98d12ea67a50538b6f7d8b5f7a1cc657efd267cde8cc1d8c0451d1340a0fb3642777544',
            ],
            'depth four parent / 2' => [
                'xpub6ERApfZwUNrhLCkDtcHTcxd75RbzS1ed54G1LkBUHQVHQKqhMkhgbmJbZRkrgZw4koxb5JaHWkY4ALHY2grBGRjaDMzQLcgJvLJuZZvRcEL',
                2,
                '044d902e1a2fc7a8755ab5b694c575fce742c48d9ff192e63df5193e4c7afe1f9c4597bb130cb16893607c6e7418c46be47b8f4a3ddbe5e6e71051393b1d673abe',
            ],
        ];
    }

    #[DataProvider('keccakBlockBoundaries')]
    public function test_keccak_256_padding_at_the_rate_boundary(int $length, string $digest): void
    {
        $this->assertSame($digest, bin2hex(CryptoKeccak::hash256(str_repeat('a', $length))));
    }

    /**
     * OpenSSL 4.1.0 dgst -keccak-256, with the indicated number of ASCII 'a' bytes.
     *
     * @return array<string, array{int, string}>
     */
    public static function keccakBlockBoundaries(): array
    {
        return [
            'empty' => [0, 'c5d2460186f7233c927e7db2dcc703c0e500b653ca82273b7bfad8045d85a470'],
            'single padding byte' => [135, '34367dc248bbd832f4e3e69dfaac2f92638bd0bbd18f2912ba4ef454919cf446'],
            'full block' => [136, 'a6c4d403279fe3e0af03729caada8374b5ca54d8065329a3ebcaeb4b60aa386e'],
            'one byte in second block' => [137, 'd869f639c7046b4929fc92a4d988a8b22c55fbadb802c0c66ebcd484f1915f39'],
        ];
    }

    #[DataProvider('invalidChildren')]
    public function test_rejects_invalid_public_children(string $extendedKey, int $index): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new CryptoAddressDerivationService)->deriveAddress('bitcoin-mainnet', $extendedKey, $index, self::BTC_REFERENCE);
    }

    /** @return array<string, array{string, int}> */
    public static function invalidChildren(): array
    {
        return [
            'negative index' => [CryptoPublicAccountFactory::EXAMPLE_XPUB, -1],
            'hardened index' => [CryptoPublicAccountFactory::EXAMPLE_XPUB, 2147483648],
            'valid checksum with an invalid secp256k1 point' => ['xpub6EsCk1uU6cJzqvP9CdsTiJwT2rF748YkPnhv5Qo8q44DG7nn2vbyt48YRqbS5WGssif2nSskqSRqPmtciBNjwP3cWNV6FCktX6XFrgwFoCN', 2],
        ];
    }
}
