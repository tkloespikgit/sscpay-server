<?php

namespace Tests\Unit;

use App\Support\CryptoPublicKey;
use Database\Factories\CryptoPublicAccountFactory;
use PHPUnit\Framework\TestCase;

class CryptoPublicKeyTest extends TestCase
{
    public function test_mainnet_and_testnet_encodings_of_the_same_public_key_share_a_family_counter(): void
    {
        $xpub = CryptoPublicAccountFactory::EXAMPLE_XPUB;
        $tpub = CryptoPublicAccountFactory::EXAMPLE_TPUB;

        $this->assertSame(CryptoPublicKey::fingerprint('bitcoin', $xpub), CryptoPublicKey::fingerprint('bitcoin', $tpub));
        $this->assertNotSame(CryptoPublicKey::fingerprint('bitcoin', $xpub), CryptoPublicKey::fingerprint('litecoin', $xpub));
    }
}
