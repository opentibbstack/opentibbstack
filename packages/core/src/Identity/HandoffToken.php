<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Spatie\Multitenancy\Models\Concerns\UsesLandlordConnection;

/**
 * One handoff token's row (Phase 2 deliverable 3, decision 0024, task T10).
 *
 * In the landlord database, naming one identity, one practice and one browser.
 * A row with a null `used_at` and an `expires_at` in the future is a token that
 * can still be spent, and nothing else is.
 *
 * ## Why this is not in `Models\Landlord`, and is internal
 *
 * The reasoning {@see TotpFactor}, {@see PasskeyFactor} and
 * {@see RecoveryCodeFactor} all give. Decision 0014 section 1 makes
 * `OpenTibbStack\Core\Models\Landlord\*` published API, and nothing outside core
 * needs this row: the application names
 * `OpenTibbStack\Core\Contracts\HandsOffToTenant` and never a model, the `Ui`
 * layer may not reach any model at all, and task T10 is a core task. Publishing
 * it would freeze its table name and its column shape for a caller that does not
 * exist. `Models\Landlord\Identity` gains no `handoffTokens()` relation either,
 * and neither does `Models\Landlord\Tenant`, for the same reason: a relation name
 * on a published model is published surface.
 *
 * It is still on the landlord connection and nowhere else:
 * `UsesLandlordConnection` takes the connection name from the multitenancy
 * configuration, so this never follows the default connection and never follows
 * whichever tenant happens to be current (AGENTS.md rules 5 and 6). It has to be
 * readable from a practice host, where the tenant's own MySQL account cannot see
 * the landlord database at all (decision 0003), which is exactly why the table is
 * central.
 *
 * ## What is a secret here and what is not
 *
 * Decision 0024 section 1 is this table's classification:
 *
 *  - `selector` is **not** a secret. It is 80 random bits whose only job is to
 *    find one row, and it cannot be presented on its own — acceptance depends on
 *    the verifier, whose hash is another column.
 *  - `token_hash` is a bcrypt digest and never the token.
 *  - `browser_handle` **is** a secret while the row is live, and this is the one
 *    place OTS stores a credential-like value in the clear. It is not hashed
 *    because the comparison has to be one `hash_equals` against a value held in a
 *    session, and hashing it would buy nothing a reader of a landlord dump could
 *    not already get around: spending the token also needs the verifier, which is
 *    hashed, and the practice-host session, which is in Redis under a tenant
 *    prefix. It is hidden from every array and JSON representation along with the
 *    hash, and the row is dead within the token's lifetime.
 *
 * There is no `key_ref` column, because nothing here goes through
 * `OpenTibbStack\Core\Casts\EncryptedText` and so there is no key to name and
 * **nothing for Phase 3 deliverable 11 to re-wrap**.
 *
 * ## Nothing is mass assignable
 *
 * `['*']` guards every attribute, including one a later migration adds.
 * {@see HandoffTokens} writes and spends rows through the connection's query
 * builder rather than through this model, so that the insert, the conditional
 * `UPDATE` and the cleanup `DELETE` are statements rather than hydrated objects
 * inside a transaction that is already holding a row lock.
 *
 * @property int $id
 * @property int $identity_id
 * @property int $tenant_id
 * @property string $selector the first 20 characters; a handle, not a secret
 * @property string $token_hash a hash of the last 40 characters; never the token
 * @property string $browser_handle secret while live; binds the row to one browser
 * @property int $credential_version what `identities.credential_version` held at issue
 * @property Carbon|null $factor_at when the second factor passed, for task T17
 * @property string $factor_method which kind of factor passed; never which credential
 * @property Carbon $expires_at
 * @property Carbon|null $used_at null while the token can still be spent
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class HandoffToken extends Model
{
    use UsesLandlordConnection;

    /**
     * The table name, as one constant rather than a literal repeated in the
     * migration, the service, the test harness and the tests.
     */
    public const string TABLE = 'identity_handoff_token';

    /**
     * Named rather than inferred, for the reason `Identity` names its own: a
     * guess from the class name would look for `handoff_tokens`.
     *
     * @var string|null
     */
    protected $table = self::TABLE;

    /**
     * @var array<string>
     */
    protected $guarded = ['*'];

    /**
     * Neither of these reaches an array, a JSON body, a log line or an exception
     * context (AGENTS.md rule 11).
     *
     * `selector` is deliberately not hidden: it is a handle that is not worth
     * protecting, and a later screen or an operator query has to be able to name
     * a row by something other than its id.
     *
     * @var list<string>
     */
    protected $hidden = [
        'token_hash',
        'browser_handle',
    ];

    /**
     * @return array<string, string>
     */
    /**
     * When the central sign-in this token comes from happened, as a Unix
     * timestamp, or null when the row cannot say (task T17).
     *
     * A method rather than a read of the attribute, for two reasons. The cast
     * below is what turns the stored value into a date, and a caller that reached
     * for the attribute would be trusting a cast to have been declared; and null
     * is a real state — a row written by a release before the column existed
     * holds one — which every caller answers as a refusal rather than as "no
     * time".
     *
     * Read through `getAttribute()` so the cast runs and the value arrives as
     * whatever the cast made it, which is the one place a type is decided.
     */
    public function sessionStartedAtTimestamp(): ?int
    {
        $value = $this->getAttribute('session_started_at');

        return $value instanceof DateTimeInterface ? $value->getTimestamp() : null;
    }

    protected function casts(): array
    {
        return [
            'factor_at' => 'datetime',
            // When the central sign-in this token comes from happened (task
            // T17). Cast like `factor_at`, which it sits beside and is
            // deliberately not: `factor_at` answers which factor opened the
            // session it came from, and this one bounds how long that session may
            // live. A re-authentication (task T17 PR B) moves neither — it writes
            // `ots.recent_*`, a vocabulary of its own — and nothing may ever move
            // this one.
            'session_started_at' => 'datetime',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }
}
