<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Spatie\Multitenancy\Models\Concerns\UsesLandlordConnection;

/**
 * One recovery code's row (Phase 2 deliverable 5, decision 0023, task T14).
 *
 * Ten rows per identity, in the landlord database, each holding a plain selector
 * and the hash of a verifier. Like {@see PasskeyFactor} there is no pending
 * state: a row exists only once a whole set has been created, and a row with a
 * null `used_at` is a code that can still be spent.
 *
 * ## Why this is not in `Models\Landlord`, and is internal
 *
 * The reasoning {@see TotpFactor} and {@see PasskeyFactor} both give. Decision
 * 0014 section 1 makes `OpenTibbStack\Core\Models\Landlord\*` published API, and
 * nothing outside core needs this row: the screens name
 * `OpenTibbStack\Core\Contracts\VerifiesRecoveryCodes` and never a model, the
 * `Ui` layer may not reach any model at all, and task T14 is a core task.
 * Publishing it would freeze its table name and its column shape for a caller
 * that does not exist. `OpenTibbStack\Core\Models\Landlord\Identity` gains no
 * `recoveryCodes()` relation either, for the same reason: a relation name on a
 * published model is published surface.
 *
 * It is still on the landlord connection and nowhere else:
 * `UsesLandlordConnection` takes the connection name from the multitenancy
 * configuration, so this never follows the default connection and never follows
 * whichever tenant happens to be current (AGENTS.md rules 5 and 6).
 *
 * ## What is a secret here and what is not
 *
 * Decision 0023 section 1 is this table's classification:
 *
 *  - `selector` is **not** a secret. It is 40 random bits whose only job is to
 *    find one row, and it cannot be presented on its own — acceptance depends on
 *    the verifier, whose hash is the other column. Decision 0021 section 4 made
 *    the same call for `credential_id`.
 *  - `code_hash` is a bcrypt digest and never the code. It is hidden from every
 *    array and JSON representation of this model, for the reason
 *    `Models\Landlord\Identity` hides `password`: a credential handed to anything
 *    that serialises a model on its way to output, a log line or an exception
 *    context is one `toArray()` away from an offline cracking attempt.
 *
 * There is no `key_ref` column, because nothing here goes through
 * `OpenTibbStack\Core\Casts\EncryptedText` and so there is no key to name and
 * nothing for Phase 3 deliverable 11 to re-wrap.
 *
 * ## Nothing is mass assignable
 *
 * `['*']` guards every attribute, including one a later migration adds.
 * {@see RecoveryCodes} inserts a whole set through the connection's query
 * builder rather than through this model, because ten rows written one at a time
 * would be ten statements inside a transaction that is already holding a row
 * lock.
 *
 * @property int $id
 * @property int $identity_id
 * @property string $selector the first 8 characters; a handle, not a secret
 * @property string $code_hash a hash of the last 16 characters; never the code
 * @property Carbon|null $used_at null while the code can still be spent
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class RecoveryCodeFactor extends Model
{
    use UsesLandlordConnection;

    /**
     * The table name, as one constant rather than a literal repeated in the
     * migration, the service and the tests.
     */
    public const string TABLE = 'identity_recovery_code';

    /**
     * Named rather than inferred, for the reason `Identity` names its own: a
     * guess from the class name would look for `recovery_code_factors`.
     *
     * @var string|null
     */
    protected $table = self::TABLE;

    /**
     * @var array<string>
     */
    protected $guarded = ['*'];

    /**
     * The hash never reaches an array, a JSON body, a log line or an exception
     * context (AGENTS.md rule 11).
     *
     * `selector` and `used_at` are deliberately not hidden: one is a handle that
     * is not worth protecting and the other is a timestamp, and a later screen
     * that says "three codes left" has to be able to read something.
     *
     * @var list<string>
     */
    protected $hidden = [
        'code_hash',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'used_at' => 'datetime',
        ];
    }

    /**
     * Whether this code can still be spent.
     */
    public function isUnused(): bool
    {
        return $this->used_at === null;
    }
}
