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
 * Encrypts one text column (task T-A2, decision 0005 layer 3).
 *
 * The general-purpose encrypted-string cast: a column classified `encrypted`
 * and not searchable, written and read only through here. `AuditEntry` uses it
 * for the actor label, the reason and the IP address, and any later model with
 * a free-text personal or clinical field uses it too. A column that needs
 * exact-match search gets a hashed index alongside it in Phase 3 and does not
 * belong here (decision 0006, AGENTS.md rule 13).
 *
 * A named cast class rather than Laravel's `'encrypted'` cast string, for the
 * reasons `TenantDatabasePassword` sets out: Phase 3 re-points one file, and
 * the architecture checkers see a published class in `OpenTibbStack\Core\Casts`,
 * which is where a model outside the package can reach it from (decision 0014
 * section 2).
 *
 * This cast calls no cryptographic primitive itself (AGENTS.md rule 14): it
 * goes through the framework's encrypter.
 *
 * ## Which key, and why a row is never re-encrypted
 *
 * The key that wrote a row is named by that row's `key_ref` column (decision
 * 0016). Null means the application encrypter's key, which until Phase 3 is
 * `APP_KEY`. Phase 3 writes new rows under the platform key and records its
 * reference, and keeps `APP_KEY` as a read key so that rows written before it
 * stay readable.
 *
 * Existing rows are never rewritten. On the audit table that is not a policy
 * but a structural fact: `UPDATE` is refused on a protected table under every
 * bypass purpose (`StatementPolicy`), so there is no re-wrap migration for an
 * audit column and there never can be one. This is the opposite of
 * `tenants.db_password` and `tenants.name`, which Phase 3 does re-wrap in a
 * data migration, because the `tenants` table is not append-only.
 *
 * It follows that a `key_ref` this version of the code cannot resolve is a
 * row from a future it does not understand. The cast refuses it (see
 * `guardKeyReference()`). There is deliberately no fallback to `APP_KEY`:
 * trying the only key available would either fail inside the encrypter with a
 * confusing message or, worse, succeed against a row that was meant to be read
 * under a different key and so hide a key-management bug.
 *
 * @implements CastsAttributes<string, string>
 */
final class EncryptedText implements CastsAttributes
{
    /**
     * The column that names the key a row was written under.
     *
     * A model with no such attribute is read and written under the application
     * encrypter's key, which is the Phase 1 state of every encrypted column in
     * OTS. A partial select that leaves the column out therefore reads as
     * "application key"; in Phase 3 that fails closed inside the encrypter
     * rather than returning the wrong plaintext, because a payload wrapped
     * under another key does not decrypt.
     */
    public const string KEY_REFERENCE = 'key_ref';

    /**
     * Decrypt the stored value.
     *
     * An empty column reads as null rather than as an empty string: the two are
     * the same absence, and the distinction would only matter to a caller that
     * wrote `''` straight into the column without going through the cast.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        self::guardKeyReference($model, $key, $attributes);

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw new RuntimeException(sprintf(
                'The [%s] column of row [%s] on [%s] holds a %s. It is written only through %s, which always '
                .'stores a string.',
                $key,
                self::describe($model),
                $model->getTable(),
                get_debug_type($value),
                self::class,
            ));
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException $exception) {
            // Neither the ciphertext nor the plaintext goes into the message:
            // this exception is reported and logged, and AGENTS.md rules 11
            // and 12 keep values and keys out of both.
            throw new RuntimeException(sprintf(
                'The [%s] column of row [%s] on [%s] cannot be decrypted. Either it was written under a key '
                .'this application cannot reach or the row was changed outside the application.',
                $key,
                self::describe($model),
                $model->getTable(),
            ), previous: $exception);
        }
    }

    /**
     * Encrypt the value on its way to the column.
     *
     * The encrypter uses a fresh IV every time, so two rows holding the same
     * text store different ciphertext and the column leaks no equality.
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
        self::guardKeyReference($model, $key, $attributes);

        if ($value === null) {
            return [$key => null];
        }

        return [$key => Crypt::encryptString($value)];
    }

    /**
     * Refuse any key reference this version of the code cannot resolve.
     *
     * Phase 1 can resolve exactly one: none. Phase 3 adds the platform key's
     * reference here, next to the key hierarchy that owns it. Until then a
     * non-null reference means a row written by a newer version of OTS against
     * the same database, and reading it under the only key available would be a
     * guess.
     *
     * The message names the row and the reference and nothing else. The
     * reference is a key *name*, never key material (AGENTS.md rule 12), and
     * the value of the column is not in the message because it is the thing
     * being protected (rule 11).
     *
     * @param  array<string, mixed>  $attributes
     */
    private static function guardKeyReference(Model $model, string $key, array $attributes): void
    {
        $reference = $attributes[self::KEY_REFERENCE] ?? null;

        if ($reference === null) {
            return;
        }

        throw new RuntimeException(sprintf(
            'The [%s] column of row [%s] on [%s] names key reference [%s], which this version of OTS cannot '
            .'resolve. The key hierarchy is Phase 3 deliverable 1. There is no fallback to the application '
            .'key: an encrypted column is read under the key that wrote it or not at all.',
            $key,
            self::describe($model),
            $model->getTable(),
            is_scalar($reference) ? (string) $reference : get_debug_type($reference),
        ));
    }

    /**
     * How a row is named in an exception message: by its key only.
     *
     * Any other column could be the personal data the cast exists to protect.
     */
    private static function describe(Model $model): string
    {
        $key = $model->getKey();

        return is_scalar($key) ? (string) $key : 'unsaved';
    }
}
