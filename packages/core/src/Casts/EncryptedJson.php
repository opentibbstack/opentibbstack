<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use JsonException;
use RuntimeException;
use SensitiveParameter;

/**
 * Encrypts one column that holds a JSON document (task T-A2).
 *
 * The audit entry's `context` column: a small bag of scalars describing what
 * happened, which can hold whatever the action it belongs to has to record, so
 * it is classified `encrypted` and not searchable like any other free-form
 * field (AGENTS.md rule 10). Laravel's own `'encrypted:json'` cast string would
 * do the mechanics; a published class is what a model outside the package can
 * reach, for the reasons `TenantDatabasePassword` sets out (decision 0014
 * section 2).
 *
 * Encryption is not reimplemented here: this cast serialises and hands the
 * string to `EncryptedText`, which is the one place the framework encrypter is
 * called for a text column. So the key rules are exactly that cast's rules,
 * including the one that matters most for the audit log:
 *
 *   the key that wrote a row is named by the row's `key_ref` column; null means
 *   the application key; a reference this version cannot resolve is refused
 *   with no fallback; and an audit row is never re-encrypted, because `UPDATE`
 *   on a protected table is refused under every bypass purpose (decision 0016).
 *
 * What goes into the column is validated before it gets here, by
 * `OpenTibbStack\Core\Audit\AuditContext`: scalars and arrays only, a depth
 * cap, a size cap and a list of denied keys. This cast is the storage half and
 * assumes nothing about the shape beyond "it is an array".
 *
 * @implements CastsAttributes<array<array-key, mixed>, array<array-key, mixed>>
 */
final class EncryptedJson implements CastsAttributes
{
    /**
     * Flags chosen so the stored document is the smallest faithful
     * representation of the array. `JSON_THROW_ON_ERROR` matters most: silently
     * storing `false` from a failed encode would lose the audit context.
     */
    private const int ENCODE_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private readonly EncryptedText $text;

    public function __construct()
    {
        $this->text = new EncryptedText;
    }

    /**
     * Decrypt and decode the stored document.
     *
     * A null or empty column reads as null rather than as an empty array, so
     * that a nullable JSON column can say "nothing here" and a NOT NULL one
     * never reaches this branch.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<array-key, mixed>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        $json = $this->text->get($model, $key, $value, $attributes);

        if ($json === null || $json === '') {
            return null;
        }

        try {
            $decoded = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            // The decrypted document is not in the message: it is the data this
            // cast exists to protect (AGENTS.md rule 11).
            throw new RuntimeException(sprintf(
                'The [%s] column of row [%s] on [%s] decrypted to something that is not JSON.',
                $key,
                self::describe($model),
                $model->getTable(),
            ), previous: $exception);
        }

        if (! is_array($decoded)) {
            throw new RuntimeException(sprintf(
                'The [%s] column of row [%s] on [%s] decrypted to a %s, not a JSON object or array.',
                $key,
                self::describe($model),
                $model->getTable(),
                get_debug_type($decoded),
            ));
        }

        return $decoded;
    }

    /**
     * Encode and encrypt the document on its way to the column.
     *
     * There is no type guard on the value, for the reason `EncryptedText::set()`
     * gives: the generic above declares the written type, so static analysis
     * rejects anything else before it runs. Something that slips past it is
     * stored as the JSON of whatever it was and refused on the way back out by
     * `get()`, which is where the model's promise of an array is kept.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, string|null>
     */
    public function set(Model $model, string $key, #[SensitiveParameter] mixed $value, array $attributes): array
    {
        if ($value === null) {
            return [$key => null];
        }

        try {
            $json = json_encode($value, self::ENCODE_FLAGS);
        } catch (JsonException $exception) {
            // A resource, a closure or a recursive structure. The values are
            // not in the message.
            throw new RuntimeException(sprintf(
                'The [%s] column of row [%s] on [%s] was given something that cannot be encoded as JSON.',
                $key,
                self::describe($model),
                $model->getTable(),
            ), previous: $exception);
        }

        return $this->text->set($model, $key, $json, $attributes);
    }

    /**
     * How a row is named in an exception message: by its key only.
     */
    private static function describe(Model $model): string
    {
        $key = $model->getKey();

        return is_scalar($key) ? (string) $key : 'unsaved';
    }
}
