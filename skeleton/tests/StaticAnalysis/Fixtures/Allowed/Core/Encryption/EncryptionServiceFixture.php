<?php

declare(strict_types=1);

namespace Tests\StaticAnalysis\Fixtures\Allowed\Core\Encryption;

/**
 * Fixture: the crypto calls banned in Fixtures/Banned/DirectCrypto.php, in a
 * path that phpstan-disallowed.neon allows. It proves the allowance for
 * OpenTibbStack\Core\Encryption works, and exists for no other reason: the real
 * encryption service arrives in Phase 3 at packages/core/src/Encryption, which
 * is the first glob on every one of those bans. Never executed.
 */
final class EncryptionServiceFixture
{
    public function cryptoIsAllowedHere(string $value, string $key, string $nonce): void
    {
        openssl_encrypt($value, 'aes-256-gcm', $key);
        sodium_crypto_secretbox($value, $nonce, $key);
        mcrypt_encrypt('rijndael-128', $key, $value, 'cbc');
        hash_hmac('sha256', $value, $key);
    }
}
