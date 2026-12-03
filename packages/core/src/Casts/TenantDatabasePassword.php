<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;
use SensitiveParameter;

/**
 * Encrypts the MySQL password of a tenant's own database user.
 *
 * Each tenant has its own MySQL user that can reach only that tenant's database
 * (decision 0003), and the application has to authenticate as that user every
 * time a tenant is made current, so the password is stored rather than hashed.
 * Stored in clear it would mean that one landlord dump hands over every tenant
 * database, which is the whole point of layer 3 in decision 0005. This cast is
 * the only way that column is written or read.
 *
 * A named cast class rather than Laravel's `'encrypted'` cast string. The
 * mechanics are the same — Laravel's encrypted cast calls the application
 * encrypter with serialisation off, which is what encryptString() and
 * decryptString() do — but a class gives two things a string cannot: Phase 3
 * re-points one file instead of a string repeated on every model, and the
 * architecture checkers see a published class in OpenTibbStack\Core\Casts,
 * which is where a model outside the package has to be able to reach it from
 * (decision 0014 section 2).
 *
 * Interim key, on purpose. This uses the application encrypter, so the key is
 * APP_KEY. Decision 0005 requires a master key on the app server with one
 * wrapped data key per tenant and a platform key for central data, all
 * versioned; that hierarchy, and the encryption service that owns it, are
 * Phase 3 deliverables 1 and 2. Until they exist this is the strongest thing
 * available that does not mean writing key handling twice. Two consequences
 * follow, and both are accepted rather than hidden:
 *
 *  - APP_KEY cannot be rotated without re-encrypting this column. There is no
 *    rotation command before Phase 3 deliverable 8, so a rotation today makes
 *    stored tenant passwords unreadable and every tenant connection fails
 *    closed with the exception below.
 *  - APP_KEY and a landlord dump together yield every tenant's database
 *    credentials. Decision 0005 keeps keys off the database server for exactly
 *    this reason, and the Phase 3 data migration that re-wraps this column
 *    under the platform key is what removes the dependency on APP_KEY.
 *
 * This cast calls no cryptographic primitive itself (AGENTS.md rule 14): it
 * goes through the framework's encrypter, and the ban on openssl_*, sodium_*,
 * mcrypt_* and hash_hmac() outside OpenTibbStack\Core\Encryption is untouched.
 *
 * @implements CastsAttributes<string, string>
 */
final class TenantDatabasePassword implements CastsAttributes
{
    /**
     * Decrypt the stored password.
     *
     * The column is NOT NULL, so a null here means a model that has not been
     * filled yet rather than a tenant without a password. That is passed
     * through: refusing it would make a fresh, unsaved model throw on every
     * attribute read.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw new RuntimeException(sprintf(
                'The [%s] column of tenant [%s] holds a %s. It is written only through %s, which always '
                .'stores a string.',
                $key,
                self::describe($model),
                get_debug_type($value),
                self::class,
            ));
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException $exception) {
            // Neither the ciphertext nor the plaintext goes into the message:
            // this exception is reported and logged, and AGENTS.md rules 11
            // and 12 keep values and keys out of both. The tenant's id is
            // enough to act on, and the previous exception carries the reason
            // the encrypter gave.
            throw new RuntimeException(sprintf(
                'The [%s] column of tenant [%s] cannot be decrypted. Either it was written under a different '
                .'APP_KEY or the row was changed outside the application. The tenant connection fails closed '
                .'until it is rewritten through %s.',
                $key,
                self::describe($model),
                self::class,
            ), previous: $exception);
        }
    }

    /**
     * Encrypt the password on its way to the column.
     *
     * The returned payload is base64 of a JSON envelope, and the encrypter uses
     * a fresh IV every time, so two tenants with the same password store
     * different ciphertext and the column leaks no equality.
     *
     * The parameter is `mixed` because the interface declares it so and PHP
     * does not allow an implementation to narrow it. There is no type guard to
     * match the one in get(): the generic above declares the written type as
     * `string`, so static analysis rejects anything else before it runs, and a
     * value that still arrives at runtime fails loudly in the encrypter rather
     * than being stored.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, string|null>
     */
    public function set(Model $model, string $key, #[SensitiveParameter] mixed $value, array $attributes): array
    {
        if ($value === null) {
            return [$key => null];
        }

        if ($value === '') {
            // A tenant MySQL user without a password would be reachable from
            // anywhere that user is allowed to connect from.
            throw new RuntimeException(sprintf(
                'The [%s] column of tenant [%s] cannot be set to an empty password.',
                $key,
                self::describe($model),
            ));
        }

        return [$key => Crypt::encryptString($value)];
    }

    /**
     * How a tenant is named in an exception message.
     *
     * The key only. The name and the subdomain would be more convenient to read
     * and would put tenant identity into logs and error reports for no reason.
     */
    private static function describe(Model $model): string
    {
        $key = $model->getKey();

        return is_scalar($key) ? (string) $key : 'unsaved';
    }
}
