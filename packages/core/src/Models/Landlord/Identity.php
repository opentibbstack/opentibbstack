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
use OpenTibbStack\Core\Identity\EmailAddress;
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
 * a membership row to permit or refuse anything, and nothing writes one. Task
 * T2 adds the account type below; time-based codes are T12, passkeys T13, MFA
 * enforcement T14 and suspension T15, each adding its own columns in its own
 * migration (AGENTS.md rules 1 and 23).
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
 * Nothing writes it either. The column is a short string, NOT NULL with no
 * default, so the database refuses a write that omits the type — but any string
 * that fits is accepted. The cast below is what closes the set: a value
 * `AccountType` does not name cannot be written through this model, and a row
 * that somehow holds one fails closed when it is read back. A hand-written row
 * can still carry an unknown value, which is a known gap rather than a
 * guarantee, and `AccountTypeColumnTest` proves it as one. Task T2a ships the
 * first writer and treats the type as **set-once**:
 * it is written with the row and never updated. Changing an account type is not
 * a supported operation in Phase 2 — a patient becoming a practice user is a
 * privilege change in substance and needs its own audit action, its own
 * re-authentication and a decision about the records the old type reached.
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
     * Task T1 ships no write path at all, so there is nothing to open yet. The
     * task that creates the first identity opens exactly what it needs, as a
     * deliberate act in one file, and audits the write (AGENTS.md rule 18).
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
    public function scopeForEmail(Builder $query, string $email): Builder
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
}
