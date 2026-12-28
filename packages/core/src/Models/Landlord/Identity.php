<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Models\Landlord;

use Illuminate\Auth\Authenticatable as AuthenticatableTrait;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Exceptions\AccountTypeIsSetOnce;
use OpenTibbStack\Core\Identity\EmailAddress;
use SensitiveParameter;
use Spatie\Multitenancy\Models\Concerns\UsesLandlordConnection;

/**
 * One person's central identity: one login for the whole platform
 * (decision 0004, Phase 2 deliverable 1).
 *
 * The landlord database holds who someone is — their login and their
 * credentials — and which tenants they belong to. What they may *do* inside a
 * tenant is held by that tenant's own database (decision 0004, decision 0018),
 * and a role assignment there carries this row's `id` with no foreign key back
 * to it. There is no shadow user row in any tenant database: one person is one
 * row here, which is what makes "one identity per person" true rather than
 * aspirational.
 *
 * It lives on the landlord connection and nowhere else. `UsesLandlordConnection`
 * takes the connection name from the multitenancy configuration, so this model
 * never follows the default connection and never follows whichever tenant
 * happens to be current (AGENTS.md rules 5 and 6).
 *
 * ## What this model does not do yet
 *
 * Task T1 ships the schema and the models. There is no sign-in, no password
 * verification, no MFA, no session and no tenant-admission check: nothing reads
 * a membership row to permit or refuse anything. Task T2 adds the account type
 * below and task T2a ships the first writer,
 * `OpenTibbStack\Core\Identity\CreateIdentity`; nothing writes a membership row
 * until task T2b. Time-based codes are T12, passkeys T13, MFA enforcement T14
 * and suspension T15, each adding its own columns in its own migration
 * (AGENTS.md rules 1 and 23).
 *
 * ## Every identity starts with no password
 *
 * `CreateIdentity` writes `password` as null, which the column is nullable for.
 * A null password means unauthenticatable by password, and that is the correct
 * state for an account that has been invited but has not set one: credentials
 * arrive with task T9, which ships central sign-in and with it the only path
 * that may give an existing identity a first password. Until then an identity
 * cannot sign in, because there is nothing to sign in to.
 *
 * ## The credential version says when the credentials last changed
 *
 * `credential_version` is a counter, raised by `ots:set-identity-password` and by
 * `ots:reset-identity-factors` (task T14, decision 0023 section 7). A pending
 * second-factor session records the value it saw, and every step that shows or
 * stores a factor secret, creates or spends a recovery code, or completes a
 * sign-in refuses when the two no longer agree — which is what makes an
 * operator's change retroactive across the ten-minute window a pending session
 * lives in. It is raised in SQL and never from a value loaded earlier, so a
 * concurrent raise cannot be lost.
 *
 * ## The account type is a fact on record, not a decision
 *
 * `account_type` says how this account signs in and nothing about what it may
 * do (decision 0004: "Account type decides how someone signs in. Role decides
 * what they can do. Never use one as a shortcut for the other"). Nothing in
 * task T2 reads it to permit or refuse anything: the refusal of patient and
 * third-party accounts at sign-in is task T9, and MFA enforcement for practice
 * users and platform admins is task T14. Both decide on the server, in one
 * place, which is why `AccountType` carries no predicate for either.
 *
 * The column is a short string, NOT NULL with no default, so the database
 * refuses a write that omits the type — but any string that fits is accepted.
 * The cast below is what closes the set: a value `AccountType` does not name
 * cannot be written through this model, and a row that somehow holds one fails
 * closed when it is read back. A hand-written row can still carry an unknown
 * value, which is a known gap rather than a guarantee, and
 * `AccountTypeColumnTest` proves it as one.
 *
 * The type is **set once**: it is written with the row and never updated.
 * Changing an account type is not a supported operation in Phase 2 — a patient
 * becoming a practice user is a privilege change in substance and needs its own
 * audit action, its own re-authentication and a decision about the records the
 * old type reached. Task T2a stopped leaving that to a writer's good behaviour:
 * {@see booted()} refuses a change on the `updating` event, and
 * {@see performUpdate()} refuses it again at the place Eloquent builds the
 * statement, which is what also covers `saveQuietly()` and `updateQuietly()` —
 * those run inside `withoutEvents()` and never reach an event. Both throw
 * `OpenTibbStack\Core\Exceptions\AccountTypeIsSetOnce`.
 *
 * A query-builder or hand-written `UPDATE` is **not** covered: it never touches
 * this class, `identities` is not a protected table, and there is no MySQL grant
 * to lean on. `AccountTypeSetOnceTest` asserts that gap as a gap.
 *
 * ## The email address is encrypted data
 *
 * `email` is classified `encrypted + searchable` and is stored plain with a
 * unique index through Phase 2 only (decision 0017). Treat the value as
 * encrypted data from now on: never log it, never put it in an exception
 * message, a URL, a cache key, a queue payload or a committed test fixture
 * (AGENTS.md rule 11), and identify an account by `id` in anything a human or a
 * log file reads. A duplicate-key violation is reported by row id, never by
 * address.
 *
 * Every address written through this model passes `EmailAddress::normalise()`,
 * and `forEmail()` normalises what it is given before it looks. Both go through
 * the one function, because Phase 3 hashes the normalised address and a lookup
 * that folded differently from the hash would silently stop finding an existing
 * account.
 *
 * ## No remember token
 *
 * The remember-token name is empty, so `getRememberToken()` returns null and
 * `setRememberToken()` does nothing. Nothing in Phase 2 asks for "remember me" —
 * session security is deliverable 13 — and a long-lived token that survives
 * sign-out is an authentication bypass surface that no deliverable needs. If one
 * is ever wanted, it arrives with its own column, its own migration and its own
 * decision about lifetime.
 *
 * Not final. Published models are the public API (decision 0014 section 1), and
 * an application may extend one. The trade is that the public surface named here
 * — the table, the relation names `memberships` and `tenants`, the scope
 * `forEmail` — is frozen, and changing it needs a proposal.
 *
 * @property int $id
 * @property string $email normalised on write; see EmailAddress
 * @property string|null $password a hash from the framework Hash facade, never a password
 * @property int $credential_version raised whenever an operator changes or removes a credential
 * @property AccountType $account_type how this account signs in; set once, never changed
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Identity extends Model implements Authenticatable
{
    use AuthenticatableTrait;
    use UsesLandlordConnection;

    /**
     * The table name, as one constant rather than a literal repeated in the
     * migration, the membership model and the tests.
     */
    public const string TABLE = 'identities';

    /**
     * Named rather than inferred, for the reason `Tenant` names its own: a
     * subclass in an application would guess from its own class name and find
     * nothing.
     *
     * @var string|null
     */
    protected $table = self::TABLE;

    /**
     * Nothing is mass assignable. `['*']` guards every attribute, including one
     * added by a later migration, so a new column is closed by default rather
     * than open until somebody remembers to list it (AGENTS.md rule 17).
     *
     * Task T2a shipped the first writer and **left this list closed**, which is
     * the deliberate act rather than an omission.
     * `OpenTibbStack\Core\Identity\CreateIdentity` fills a new row with
     * `forceFill()` in one file, the way `CreateTenant` fills a tenant and
     * `AuditLog` fills an entry, and audits the write (AGENTS.md rule 18).
     *
     * Opening `$fillable` was measured and rejected. `$guarded = ['*']` with an
     * empty `$fillable` makes this model *totally guarded*, and `Model::fill()`
     * throws `MassAssignmentException` in that state; listing even one attribute
     * ends it, and `fill()` then silently discards `account_type` instead of
     * refusing it. `forceFill()` bypasses this guard and not the cast, so the
     * account-type vocabulary is still closed on the way in.
     *
     * @var array<string>
     */
    protected $guarded = ['*'];

    /**
     * Keep the password hash out of every array and JSON representation of the
     * model.
     *
     * The hash is not a secret of the same kind as a password, but it is a
     * credential: handing it to anything that serialises a model on its way to
     * output, a log line or an exception context puts it where an offline
     * cracking attempt can reach it, which is otherwise one `toArray()` away.
     *
     * `email` is deliberately *not* hidden. It is the one thing a sign-in
     * screen, a tenant picker and an impersonation banner have to render, and
     * hiding it here would only move the problem into every caller that needs
     * it. Rule 11 bans logs, exception messages, URLs, cache keys, queue
     * payloads, analytics and committed fixtures — not a rendered page.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
    ];

    /**
     * The account type is read back as the enum, never as a loose string.
     *
     * The cast is the only thing that closes the vocabulary: a value the enum
     * does not name cannot be set on the model and cannot be read off a row. The
     * column itself is a short string and accepts any value that fits, so a
     * hand-written row, a seeder or a future procedural page can store a type
     * the platform does not name. It will fail closed the first time this model
     * reads it, which is the honest extent of the guarantee.
     *
     * A database-level closed set was built first, as a MySQL `ENUM`, and
     * rejected: MySQL gives a NOT NULL `ENUM` an implicit default of its first
     * value, so an insert that omitted the column silently stored the most
     * privileged type instead of being refused. The migration records the
     * measurement.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'account_type' => AccountType::class,
        ];
    }

    /**
     * The set-once rule for the account type, on the event pipeline
     * (decision 0004, task T2a).
     *
     * On `updating` rather than on `saving`, because `saving` also fires for the
     * insert that writes the type in the first place — and the attribute is
     * dirty there by definition. An update is the only thing being refused.
     *
     * `isDirty()` compares the cast value, so saving a row whose type has not
     * moved is not a change and is not refused: re-saving an identity for any
     * other reason must keep working.
     *
     * This is the readable half and not the whole: `saveQuietly()` and
     * `updateQuietly()` run inside `withoutEvents()`, so they never reach here.
     * {@see performUpdate()} is what covers those.
     */
    protected static function booted(): void
    {
        static::updating(static function (self $identity): void {
            $identity->refuseAnAccountTypeChange();
        });
    }

    /**
     * The set-once rule again, at the place Eloquent builds the `UPDATE`.
     *
     * The same reasoning `AuditEntry` gives for overriding this method: the
     * routes Eloquent offers to an update are many, the `*Quietly` variants exist
     * precisely to skip the events, and each of them is one autocomplete away.
     * Every Eloquent route that issues an `UPDATE` for this model passes through
     * here — `save()`, `saveQuietly()`, `update()`, `updateQuietly()`,
     * `updateOrFail()`, `push()` — so this is the wall and the event above is the
     * one a reader notices.
     *
     * What is still not covered, recorded rather than left to be discovered: a
     * query-builder or hand-written `UPDATE`, which never touches this class.
     * `identities` is not a protected table, so `StatementPolicy` has nothing to
     * say about it either, and there is no MySQL grant to lean on until decision
     * 0007's narrower account arrives in Phase 4. `AccountTypeSetOnceTest`
     * asserts that gap as a gap.
     *
     * @param  Builder<static>  $query
     */
    protected function performUpdate(Builder $query): bool
    {
        $this->refuseAnAccountTypeChange();

        return parent::performUpdate($query);
    }

    /**
     * Throw when this row's account type has been moved.
     *
     * @throws AccountTypeIsSetOnce
     */
    private function refuseAnAccountTypeChange(): void
    {
        if ($this->exists && $this->isDirty('account_type')) {
            throw AccountTypeIsSetOnce::forIdentity($this->identityKey());
        }
    }

    /**
     * No "remember me" column exists, and an empty name is how Laravel is told
     * so: `getRememberToken()` returns null and `setRememberToken()` does
     * nothing, rather than the session guard writing to a column that is not
     * there.
     *
     * Overridden as a method rather than by redeclaring the trait's
     * `$rememberTokenName` property. A class may only redeclare a trait's
     * property with the same initial value, and the point here is to change it.
     */
    public function getRememberTokenName(): string
    {
        return '';
    }

    /**
     * Every membership this identity holds, one row per tenant.
     *
     * @return HasMany<IdentityTenant, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(IdentityTenant::class, 'identity_id');
    }

    /**
     * The tenants this identity belongs to.
     *
     * A membership is not an authorisation decision: it says that access exists,
     * not what it permits. What the identity may do inside one of these tenants
     * is held in that tenant's own database and is resolved there.
     *
     * @return BelongsToMany<Tenant, $this>
     */
    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class, IdentityTenant::TABLE, 'identity_id', 'tenant_id')
            ->withTimestamps();
    }

    /**
     * Find by email address, through the one normalisation.
     *
     * Named `forEmail` rather than `whereEmail` on purpose: Eloquent resolves
     * `where<Attribute>()` dynamically, so a scope by that name would read like
     * the magic method it shadows and a caller could not tell from the call site
     * whether the address was normalised.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForEmail(Builder $query, #[SensitiveParameter] string $email): Builder
    {
        return $query->where('email', EmailAddress::normalise($email));
    }

    /**
     * Normalise on the way in, so a stored address and a looked-up address are
     * folded by the same function (decision 0017).
     *
     * On the attribute rather than in a caller because this has to hold for
     * every write path there will ever be, including one in an application that
     * extends this model.
     *
     * A mutator and no accessor: what is read back is what the column holds,
     * which after a write is the normalised address already.
     *
     * @return Attribute<never, string>
     */
    protected function email(): Attribute
    {
        return Attribute::set(
            static fn (string $value): string => EmailAddress::normalise($value),
        );
    }

    /**
     * The row's key, narrowed to what an exception message can carry.
     *
     * The same shape `AuditEntry` uses, and for the same reason: `getKey()` is
     * `mixed`, and an exception message takes a scalar.
     */
    private function identityKey(): int|string|null
    {
        $key = $this->getKey();

        return is_int($key) || is_string($key) ? $key : null;
    }
}
