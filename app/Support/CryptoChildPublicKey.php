<?php

namespace App\Support;

use Brick\Math\BigInteger;
use DomainException;
use InvalidArgumentException;
use SensitiveParameter;

final class CryptoChildPublicKey
{
    private const FIELD_PRIME = 'FFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEFFFFFC2F';

    private const GROUP_ORDER = 'FFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEBAAEDCE6AF48A03BBFD25E8CD0364141';

    /** ASN.1 SubjectPublicKeyInfo header for a compressed secp256k1 public key. */
    private const COMPRESSED_SPKI_HEADER = '3036301006072a8648ce3d020106052b8104000a032200';

    /** BIP32 CKDpub at one non-hardened index, serialized as an uncompressed SEC1 point. */
    public static function derive(#[SensitiveParameter] string $payload, int $index): string
    {
        if ($index < 0 || $index > 0x7FFFFFFF) {
            throw new InvalidArgumentException('Public child derivation requires a non-hardened index.');
        }
        if (strlen($payload) !== 78 || ! in_array($payload[45], ["\x02", "\x03"], true)) {
            throw new InvalidArgumentException('Invalid compressed parent public key.');
        }

        $parent = substr($payload, 45, 33);
        $chainCode = substr($payload, 13, 32);
        $digest = hash_hmac('sha512', $parent.pack('N', $index), $chainCode, true);

        return self::addTweak($parent, substr($digest, 0, 32));
    }

    private static function addTweak(string $parent, string $tweak): string
    {
        $der = hex2bin(self::COMPRESSED_SPKI_HEADER).$parent;
        $key = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".base64_encode($der)."\n-----END PUBLIC KEY-----\n");
        $point = $key === false ? null : openssl_pkey_get_details($key)['ec'] ?? null;
        if (! isset($point['x'], $point['y']) || str_pad($point['x'], 32, "\0", STR_PAD_LEFT) !== substr($parent, 1)) {
            throw new InvalidArgumentException('Invalid secp256k1 parent public point.');
        }
        if (strcmp($tweak, hex2bin(self::GROUP_ORDER)) >= 0) {
            throw new DomainException('BIP32 child tweak exceeds the secp256k1 scalar range.');
        }
        if ($tweak === str_repeat("\0", 32)) {
            return "\x04".substr($parent, 1).str_pad($point['y'], 32, "\0", STR_PAD_LEFT);
        }

        // The scalar is the public HMAC tweak. OpenSSL computes tweak * G.
        $offsetKey = openssl_pkey_new(['ec' => ['curve_name' => 'secp256k1', 'd' => $tweak]]);
        $offset = $offsetKey === false ? null : openssl_pkey_get_details($offsetKey)['ec'] ?? null;
        if (! isset($offset['x'], $offset['y'], $offset['d']) || str_pad($offset['d'], 32, "\0", STR_PAD_LEFT) !== $tweak) {
            throw new DomainException('OpenSSL could not compute the secp256k1 public derivation tweak.');
        }

        $x = BigInteger::fromBytes($point['x'], false);
        $y = BigInteger::fromBytes($point['y'], false);
        $offsetX = BigInteger::fromBytes($offset['x'], false);
        $offsetY = BigInteger::fromBytes($offset['y'], false);
        $field = BigInteger::fromBase(self::FIELD_PRIME, 16);
        if ($x->isEqualTo($offsetX)) {
            if (! $y->isEqualTo($offsetY) || $y->isZero()) {
                throw new DomainException('BIP32 child public key is the point at infinity.');
            }
            $numerator = $x->power(2)->multipliedBy(3);
            $denominator = $y->multipliedBy(2);
        } else {
            $numerator = $offsetY->minus($y);
            $denominator = $offsetX->minus($x);
        }
        $slope = $numerator->multipliedBy($denominator->mod($field)->modInverse($field))->mod($field);
        $childX = $slope->power(2)->minus($x)->minus($offsetX)->mod($field);
        $childY = $slope->multipliedBy($x->minus($childX))->minus($y)->mod($field);

        return "\x04".str_pad($childX->toBytes(false), 32, "\0", STR_PAD_LEFT).str_pad($childY->toBytes(false), 32, "\0", STR_PAD_LEFT);
    }
}
