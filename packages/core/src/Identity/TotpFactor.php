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
use OpenTibbStack\Core\Casts\EncryptedText;
use Spatie\Multitenancy\Models\Concerns\UsesLandlordConnection;

/**
 * One identity's time-based second factor (Phase 2 deliverable 5, decision 0020,
 * task T12).
 *
 * One row per identity, in the landlord database, holding the shared secret,
 * whether enrolment was finished and the last time step a code was accepted at.
 *
 * ## Why this is not in `Models\Landlord`, and is internal
 *
 * Decision 0014 section 1 makes `OpenTibbStack\Core\Models\Landlord\*` published
 * API — "a change to a published model's public surface … needs a proposal" —
 * and section 3 gives it its own Deptrac layer, `CoreLandlordModels`. Nothing
 * outside core needs this row: the sign-in screens name
 * `OpenTibbStack\Core\Contracts\VerifiesSecondFactor` and never a model,
 * the `Ui` layer may not reach any model at all, and tasks T13 and T14 are core
 * tasks. Publishing it would freeze its table name, its casts and its column
 * shape for the sake of a caller that does not exist, so it sits in
 * `OpenTibbStack\Core\Identity` and is `CoreInternal` to Deptrac instead
 * (decision 0014 section 3: "everything else under `OpenTibbStack\Core\*`").
 * The task that first needs it from outside core moves it, with a proposal.
 *
 * For the same reason `OpenTibbStack\Core\Models\Landlord\Identity` gains
 * **no** `totp()` relation: a relation name on a published model is published
 * surface, and {@see VerifyTotp} reads this row by `identity_id` without one.
 *
 * It is still an Eloquent model and still on the landlord connection and nowhere
 * else: `UsesLandlordConnection` takes the connection name from the multitenancy
 * configuration, so this never follows the default connection and never follows
 * whichever tenant happens to be current (AGENTS.md rules 5 and 6).
 *
 * ## The secret is a credential
 *
 * Stored through {@see EncryptedText} under the application encrypter, with
 * `key_ref` naming the key that wrote it (decisions 0016 and 0020). It is hidden
 * from every array and JSON representation of the model, so it cannot reach
 * output, a log line or an exception context (AGENTS.md rule 11), and Phase 3
 * deliverable 11 re-wraps the column onto the platform key.
 *
 * ## Nothing is mass assignable
 *
 * `['*']` guards every attribute, including one a later migration adds.
 * {@see VerifyTotp} fills a new row with `forceFill()`, the way `CreateTenant`
 * fills a tenant and `CreateIdentity` fills an identity, and writes `key_ref`
 * before `secret` because the cast reads the reference out of the attributes it
 * is handed and `forceFill()` assigns in order.
 *
 * @property int $id
 * @property int $identity_id
 * @property string|null $secret Base32, no padding; a credential, never logged
 * @property string|null $key_ref the key that wrote `secret`; null is the application encrypter's
 * @property Carbon|null $confirmed_at null while enrolment is pending
 * @property int|null $last_step the last accepted RFC 6238 step; replay protection
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class TotpFactor extends Model
{
    use UsesLandlordConnection;

    /**
     * The table name, as one constant rather than a literal repeated in the
     * migration, the service and the tests.
     */
    public const string TABLE = 'identity_totp';

    /**
     * Named rather than inferred, for the reason `Identity` names its own: a
     * guess from the class name would look for `totp_factors`.
     *
     * @var string|null
     */
    protected $table = self::TABLE;

    /**
     * @var array<string>
     */
    protected $guarded = ['*'];

    /**
     * The secret never reaches an array, a JSON body, a log line or an exception
     * context.
     *
     * `last_step` and `confirmed_at` are deliberately not hidden: they are a
     * counter and a timestamp, and a screen that says "enrolled on" is a screen
     * a later phase may want.
     *
     * @var list<string>
     */
    protected $hidden = [
        'secret',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'secret' => EncryptedText::class,
            'confirmed_at' => 'datetime',
            'last_step' => 'integer',
        ];
    }

    /**
     * Whether enrolment was finished.
     *
     * A row with a null `confirmed_at` is a secret that was shown and never
     * confirmed. {@see VerifyTotp} treats it as no factor at all at sign-in —
     * same answer, same cost — and as the one row enrolment may still confirm.
     */
    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }
}
