<?php

declare(strict_types=1);

namespace Tests\StaticAnalysis\Fixtures\Banned;

/**
 * Fixture: cryptographic primitives called outside the framework encryption
 * service (rule 14). The same calls in
 * tests/StaticAnalysis/Fixtures/Allowed/Core/Encryption must stay unreported.
 * Never executed.
 *
 * mcrypt_* was removed in PHP 7.2 and no longer exists. The ban is kept so a
 * copied-in legacy snippet is still reported, and the fixture test matches on
 * the ots.* identifier, not on the unknown-function error PHPStan adds here.
 */
final class DirectCrypto
{
    public function directCrypto(string $value, string $key, string $nonce): void
    {
        openssl_encrypt($value, 'aes-256-gcm', $key); // EXPECT: ots.crypto.openssl
        sodium_crypto_secretbox($value, $nonce, $key); // EXPECT: ots.crypto.sodium
        mcrypt_encrypt('rijndael-128', $key, $value, 'cbc'); // EXPECT: ots.crypto.mcrypt
        hash_hmac('sha256', $value, $key); // EXPECT: ots.crypto.hashHmac
    }
}
