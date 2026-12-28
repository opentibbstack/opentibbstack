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
 * One passkey credential (Phase 2 deliverable 5, decision 0021 section 4,
 * task T13).
 *
 * Many rows per identity, capped at {@see self::MAXIMUM_PER_IDENTITY}. Unlike
 * {@see TotpFactor} there is no pending state: a row exists only after a
 * registration ceremony has been verified, so every row counts as enrolled.
 *
 * ## Why this is not in `Models\Landlord`, and is internal
 *
 * The same reasoning {@see TotpFactor} gives. Decision 0014 section 1 makes
 * `OpenTibbStack\Core\Models\Landlord\*` published API, and nothing outside core
 * needs this row: the screens name
 * `OpenTibbStack\Core\Contracts\VerifiesPasskeys` and never a model, the `Ui`
 * layer may not reach any model at all, and task T14 is a core task. Publishing it
 * would freeze its table name, its casts and its column shape for a caller that
 * does not exist. `OpenTibbStack\Core\Models\Landlord\Identity` gains no
 * `passkeys()` relation either, for the same reason: a relation name on a
 * published model is published surface.
 *
 * It is still on the landlord connection and nowhere else.
 *
 * ## What is a secret here and what is not
 *
 * Decision 0021 section 4 is this table's classification, and it is deliberately
 * uneven:
 *
 *  - `credential_id` and `public_key` are **not** secrets. A credential id is a
 *    random handle that travels in the clear in every `allowCredentials` list,
 *    and a public key is public by construction; neither can produce a signature,
 *    which is what the private key on the authenticator does and never leaves it.
 *  - `label` **is** personal data. It is free text somebody typed about their own
 *    device, and people type names. It goes through {@see EncryptedText} and is
 *    hidden from every array and JSON form of this model.
 *
 * So this model hides `label` and not the key — which reads backwards until the
 * sentence above, and is why the sentence is here.
 *
 * ## Nothing is mass assignable
 *
 * `['*']` guards every attribute, including one a later migration adds.
 * {@see VerifyPasskey} fills a new row with `forceFill()`, the way
 * `CreateIdentity` fills an identity, and writes `key_ref` before `label` because
 * the cast reads the reference out of the attributes it is handed and
 * `forceFill()` assigns in order (decision 0016).
 *
 * @property int $id
 * @property int $identity_id
 * @property string $credential_id raw bytes; a handle, not a secret
 * @property string $public_key COSE-encoded public key; public by construction
 * @property string|null $label what the person called this device; personal data
 * @property string|null $key_ref the key that wrote `label`; null is the application encrypter's
 * @property string|null $transports device class, as the authenticator reported it
 * @property int $sign_count the last accepted signature counter
 * @property Carbon|null $last_used_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class PasskeyFactor extends Model
{
    use UsesLandlordConnection;

    /**
     * The table name, as one constant rather than a literal repeated in the
     * migration, the service and the tests.
     */
    public const string TABLE = 'identity_passkey';

    /**
     * How many passkeys one identity may hold (decision 0021 section 4).
     *
     * Ten is generous for a real person — a phone, a laptop and two hardware
     * keys is four — and it is a ceiling rather than a target. It exists because
     * rows that can be written without limit are a growth path with no ceiling.
     * Task T18 added a wait ladder in front of confirming an enrolment, which
     * slows that path down without bounding it, so this cap is still the thing
     * that bounds it. A service constant and not a schema constraint, so task T14 or an
     * admin screen can revisit it without a migration.
     */
    public const int MAXIMUM_PER_IDENTITY = 10;

    /**
     * How long a label may be, in characters.
     *
     * Measured with `mb_strlen`, not `strlen`: a person naming a device in a
     * non-Latin script must get the same allowance as one naming it in English.
     */
    public const int LABEL_MAX_LENGTH = 64;

    /**
     * @var string|null
     */
    protected $table = self::TABLE;

    /**
     * @var array<string>
     */
    protected $guarded = ['*'];

    /**
     * The label never reaches an array, a JSON body, a log line or an exception
     * context (AGENTS.md rule 11).
     *
     * `credential_id` and `public_key` are deliberately **not** hidden: neither
     * is personal data or a secret, and a later admin screen that lists somebody's
     * keys has to be able to render something. See the class docblock for why
     * that is the right way round.
     *
     * @var list<string>
     */
    protected $hidden = [
        'label',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'label' => EncryptedText::class,
            'sign_count' => 'integer',
            'last_used_at' => 'datetime',
        ];
    }
}
