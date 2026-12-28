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
 * One browser that has completed a sign-in for one account (Phase 2 deliverable
 * 14, decision 0027, task T18).
 *
 * The row behind the allowance that stops a stranger who knows only somebody's
 * address from keeping them out. A browser that has signed in for this account
 * before gets a password ladder of its own, so the shared ladder being full says
 * nothing about what the owner's own machine may do.
 *
 * ## One handle, several accounts
 *
 * A practice computer is shared. So the cookie holds one handle and the table is
 * unique on `(handle, identity_id)`: two people on one browser each get a row and
 * each keeps their own ladder. At most {@see MAXIMUM_PER_IDENTITY} rows per
 * identity, oldest by `last_seen_at` evicted, so somebody who signs in from a new
 * machine every week does not accumulate rows for ever.
 *
 * ## Why this is not in `Models\Landlord`, and is internal
 *
 * The reasoning {@see TotpFactor}, {@see PasskeyFactor} and
 * {@see RecoveryCodeFactor} all give. Decision 0014 section 1 makes
 * `OpenTibbStack\Core\Models\Landlord\*` published API, and nothing outside core
 * needs this row. `Models\Landlord\Identity` gains no relation either, for the
 * same reason: a relation name on a published model is published surface.
 *
 * ## What is a secret here and what is not
 *
 * - `handle` is 16 bytes from `random_bytes()`, hex, 32 characters — minted and
 *   checked by {@see HandoffCode::freshHandle()} and {@see HandoffCode::isHandle()},
 *   which already hold exactly that value's shape for the handoff's browser
 *   handle. A third copy of sixteen random bytes and a hex check would be a third
 *   place to get it wrong. It is **a secret while its rows are live**, on decision 0024
 *   section 3's terms for `browser_handle`: whoever learns one holds whatever
 *   allowance its rows carry. So it is hidden from every array and JSON
 *   representation of this model, never logged, never in an exception message,
 *   never in a cache key — {@see AttemptCounter} keys this allowance by the row
 *   **id** — never in a queue payload and never in a committed fixture
 *   (AGENTS.md rule 11).
 * - `identity_id` is a record id and plain, and is the handle every query uses.
 * - `last_seen_at` is a timestamp. It is also the expiry: {@see KnownBrowsers}
 *   enforces {@see LIFETIME_DAYS} from it on the server, so a cookie that
 *   outlived its welcome buys nothing even though the browser still sends it.
 *
 * It carries nothing personal: no address, no device label, no IP and no user
 * agent. A row says "some browser finished a sign-in for this account", which is
 * the whole of what the allowance needs.
 *
 * There is no `key_ref` column, because nothing here goes through
 * `OpenTibbStack\Core\Casts\EncryptedText` and so there is no key to name and
 * nothing for Phase 3 deliverable 11 to re-wrap.
 *
 * ## Nothing is mass assignable
 *
 * `['*']` guards every attribute, including one a later migration adds.
 *
 * @property int $id
 * @property int $identity_id
 * @property string $handle the cookie value; a secret while its rows are live
 * @property Carbon $last_seen_at when this browser last completed a sign-in
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class KnownBrowser extends Model
{
    use UsesLandlordConnection;

    /**
     * The table name, as one constant rather than a literal repeated in the
     * migration, the service and the tests.
     */
    public const string TABLE = 'identity_known_browser';

    /**
     * How many browsers one account may be remembered on.
     *
     * Ten, which is the cap {@see PasskeyFactor} uses and for the same reason: it
     * is more machines than anybody works from and few enough that the table
     * cannot be grown without bound by signing in from fresh browsers.
     */
    public const int MAXIMUM_PER_IDENTITY = 10;

    /**
     * How long a row stays live, in days, measured from `last_seen_at`.
     *
     * Enforced in the query and not by a scheduled sweep, because there is no
     * scheduler for landlord rows in Phase 2 and a row past its day is simply a
     * row nothing matches.
     */
    public const int LIFETIME_DAYS = 90;

    /**
     * Named rather than inferred, for the reason `Identity` names its own: a
     * guess from the class name would look for `known_browsers`.
     *
     * @var string|null
     */
    protected $table = self::TABLE;

    /**
     * @var array<string>
     */
    protected $guarded = ['*'];

    /**
     * The handle never reaches an array, a JSON body, a log line or an exception
     * context (AGENTS.md rule 11).
     *
     * @var list<string>
     */
    protected $hidden = [
        'handle',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
        ];
    }
}
