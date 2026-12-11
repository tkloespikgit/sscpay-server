<?php

namespace Database\Factories;

use App\Models\CryptoPublicAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CryptoPublicAccount>
 */
class CryptoPublicAccountFactory extends Factory
{
    /** Public test vectors from Tatum's example extended public key, independently checked with OpenSSL. */
    public const EXAMPLE_XPUB = 'xpub6EsCk1uU6cJzqvP9CdsTiJwT2rF748YkPnhv5Qo8q44DG7nn2vbyt48YRsNSUYS44jFCW9gwvD9kLQu9AuqXpTpM1c5hgg9PsuBLdeNncid';

    public const EXAMPLE_TPUB = 'tpubDFEqGFj9otGT7iZzeprYvEGpMyLm3X3owRJDRxrHAxp71QTV79T52VoNfuTE13PHrdn77jCpTJyo2bPkZmgmhuGe5Cq1NCodTrmkPh3D6yW';

    public const ETH_ADDRESSES = [
        '0x6D7abd9f164DB455E5AaBFB5A53307e8D5657555',
        '0xfBc28b67B816C295816A799D5b0447ABe700Fa69',
        '0x2500AE5D55827090B0966F01925a17602CB1b431',
        '0xa782CaeFCbFd4453B76799e412F8Bb3771383713',
    ];

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'fingerprint' => hash('sha256', fake()->uuid()), 'family' => 'ethereum', 'extended_public_key' => self::EXAMPLE_XPUB, 'derivation_profile' => 'tatum-v3-ethereum-v1', 'next_index' => 2,
        ];
    }
}
