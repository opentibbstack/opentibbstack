<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\DriverDiagnosis;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Models\Landlord\Identity;
use OpenTibbStack\Core\Models\Landlord\IdentityTenant;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use SensitiveParameter;
use Throwable;

/**
 * Gives one identity access to one practice: the first thing that ever writes
 * the `identity_tenant` table (Phase 2 deliverable 1, decisions 0004 and 0008,
 * task T2b).
 *
 * The identity_tenant migration records the debt this pays: "Nothing reads a
 * membership in task T1 … and nothing writes one. The task that grants the
 * first membership resolves both ids on the server, never from input (AGENTS.md
 * rule 17), and audits the write (AGENTS.md rule 18)." This is that task.
 * `OpenTibbStack\Core\Console\AddIdentityMembershipCommand` is the terminal
 * wrapper in front of it, and owns the conversation; this owns the write, the
 * transaction, the lock, the audit and what a failure may say.
 *
 * ## What a membership is, and what it is not
 *
 * It records that access exists and when it was granted. It does **not** say
 * what the access permits: roles and permissions live in each tenant's own
 * database (decision 0018), and nothing here grants one. Account type decides
 * how someone signs in, role decides what they can do, and neither is a
 * shortcut for the other (decision 0004).
 *
 * ## The tenant's state is read under a row lock, inside the transaction
 *
 * The first thing {@see add()} does, with the transaction already open, is read
 * the tenant's row again by id with `lockForUpdate()` — because the model it
 * was handed may be minutes old. A console run resolves the tenant, may then
 * prompt for an email address, and only then gets here, so another operator can
 * have suspended that practice in between. Every decision after that read uses
 * the row: whether the tenant is still there at all, and whether its state
 * permits a membership being added.
 *
 * The lock is what makes the decision and the insert one fact rather than two.
 * `ChangeTenantState` cannot hold one — its migration step runs for minutes in
 * another database, which is why it uses a compare-and-set instead — but here
 * the decision and the write it governs are two statements apart.
 *
 * There is nothing for the lock to collide with in the framework today: the only
 * other writer of `tenants.state` is `ChangeTenantState`, whose own write is one
 * UPDATE inside one short landlord transaction. What the lock buys is that a
 * state change landing between this read and this insert waits, rather than
 * being half-applied either side of it.
 *
 * `lockForUpdate()` is a query-builder method that appends the clause itself, so
 * no SQL is built here (AGENTS.md rule 21), and the statement names no protected
 * table, so `StatementPolicy`'s refusal of `FOR UPDATE` — which exists for the
 * append-only audit log — never applies to it. `TenantWriteGate` does not apply
 * either: it returns immediately unless the connection is the tenant
 * connection, and every statement here is a landlord statement.
 *
 * ## Which states permit a membership
 *
 * `active` and `read-only`, as an explicit allowlist in this class
 * ({@see PERMITTED_STATES}), and deliberately **not** through
 * `TenantWorkStates`. That class answers two different questions — may
 * background work run for this practice, and may a statement write to its
 * database — and adding a third caller would mean a later change to either
 * silently changing who may be given access to a practice.
 *
 * A practice in `read-only` is never cut off from its own records (decision
 * 0008), and somebody has to be able to read them, so a membership may be added
 * there. `suspended` is a notice page with no logins and `exited` admits nothing
 * but the platform admin's exit tools, so neither is a practice anybody may be
 * given access to.
 *
 * ## There is no "does it already exist" check before the insert
 *
 * A duplicate pair is found by letting the unique index refuse the insert, and
 * the colliding row is looked up only afterwards, to name it by `id`. A
 * missing identity is found by letting the foreign key refuse it. Both are the
 * reading {@see CreateIdentity} gives: a read-then-write would be the slower
 * answer and the weaker one, because two runs in the same second would both pass
 * the read and only the index would stop the second. The cost is one consumed
 * auto-increment value per refused attempt, which no one counts.
 *
 * A duplicate is told apart from a missing parent row by the **driver error
 * number** off `errorInfo`, not by the SQLSTATE: MySQL reports 1062 and 1452
 * both as 23000. And because the tenant row has been read and locked inside this
 * transaction, a 1452 here can only be the identity side of the row.
 *
 * ## What is audited
 *
 * Two actions. `identity_membership.added` is written **inside the same landlord
 * transaction** as the insert, so neither lands without the other: if the audit
 * write fails, the membership does not exist. `identity_membership.add_refused`
 * is written outside the transaction that has just rolled back, or it would roll
 * back with it — the shape `ChangeTenantState` and {@see CreateIdentity} use —
 * and it tolerates its own failure, so a landlord database that cannot be
 * reached never replaces the refusal the operator is about to read with a
 * different exception.
 *
 * `writeTolerantly()` is deliberately not used: that allowlist is
 * `ots:migrate-landlord` alone and
 * `skeleton/tests/Architecture/TolerantAuditWriteAllowlistTest.php` fails if a
 * second caller appears.
 *
 * **No address reaches an audit entry.** Not the action, not the subject id, not
 * the context, not the reason. `subject_id` is the membership row id, null on a
 * refusal because there is no record to point at; `tenant_id` is the tenant,
 * because unlike an identity a membership *is* about one practice; and the
 * context carries the identity id and, on a refusal, the slug.
 *
 * ## What a failure may say
 *
 * Never the driver's own message, for the reason {@see CreateIdentity} gives at
 * length: T12b's `mask_bindings_in_exception_messages` masks the bindings
 * Laravel substitutes, not the driver's reason. So a `QueryException` from this
 * table is never rendered, never attached and **never passed to `report()`**;
 * what leaves is a sentence {@see MembershipRefused} writes plus
 * `DriverDiagnosis`'s pair of codes.
 *
 * ## What this does not do
 *
 * No removal path: both foreign keys restrict on delete, and what happens to the
 * record of who had access to a practice's records is a question Phase 8 must
 * answer in writing. No account-type change, no password, no sign-in, and no
 * per-tenant suspension — that is task T15, which adds a column to this row
 * rather than deleting it.
 *
 * Internal (decision 0014 section 3), so an application's automation runs
 * `ots:add-identity-membership` rather than calling this: the command is the
 * reachable entry point. The MASTERPLAN open item about publishing the tenancy
 * surface in Phase 6 covers this class with it.
 */
final class AddIdentityMembership
{
    /**
     * The audit actions this writes. Public because the tests, the audit viewer
     * (Phase 4) and the documentation all name them.
     */
    public const string AUDIT_ACTION_ADDED = 'identity_membership.added';

    public const string AUDIT_ACTION_REFUSED = 'identity_membership.add_refused';

    /**
     * The audit subject type: a kind of thing, not a class name.
     */
    public const string AUDIT_SUBJECT = 'identity_membership';

    /**
     * MySQL's error number for a duplicate key.
     */
    public const int DUPLICATE_KEY = 1062;

    /**
     * MySQL's error number for an insert whose parent row does not exist.
     *
     * Declared here rather than read off {@see CreateIdentity}: 1062 appears in
     * both writers because both tables carry a unique index, and a membership
     * writer that had to reach into the identity writer for a driver constant
     * would couple the two for no gain.
     */
    public const int FOREIGN_KEY_MISSING = 1452;

    /**
     * The tenant states a membership may be added in. See the class docblock
     * for why this list is here and not in `TenantWorkStates`.
     *
     * @var list<TenantState>
     */
    private const array PERMITTED_STATES = [
        TenantState::Active,
        TenantState::ReadOnly,
    ];

    public function __construct(
        private readonly WritesAudit $audit,
        private readonly DatabaseManager $databaseManager,
    ) {}

    /**
     * Whether a tenant in this state may be given a new member.
     *
     * Public so a caller can say so before asking a person for anything, and so
     * a test can assert the allowlist without a database.
     */
    public static function permits(TenantState $state): bool
    {
        return in_array($state, self::PERMITTED_STATES, true);
    }

    /**
     * Add one membership for the identity that holds this address.
     *
     * The lookup is through `forEmail`, the one scope that folds the address the
     * same way every write does (decision 0017). Only the id is selected:
     * nothing here needs the row, and a model would carry the address into
     * memory for no reason.
     *
     * @param  string  $address  A normalised address that has already passed
     *                           {@see EmailAddressInput}. Resolved on the server
     *                           by the caller and never printed back.
     *
     * @throws MembershipRefused when no membership was added.
     */
    public function addByAddress(#[SensitiveParameter] string $address, Tenant $tenant): IdentityTenant
    {
        // Called statically rather than on a builder: `forEmail` is a model
        // scope, and reaching it through `query()` is a dynamic call to a static
        // method, which the strict analysis rules refuse.
        $id = Identity::forEmail($address)->value('id');

        if (! is_int($id)) {
            $refusal = MembershipRefused::noIdentityForAddress();

            // Audited even though nothing was attempted against the membership
            // table: unlike an address that failed the edge checks, this one was
            // well formed and was looked up, so a platform admin trying to give
            // access to an account that does not exist is a thing that happened.
            $this->auditRefusal(null, $tenant->id, $refusal->refusal);

            throw $refusal;
        }

        return $this->add($id, $tenant);
    }

    /**
     * Add one membership, or throw having written nothing.
     *
     * @param  int  $identityId  Resolved on the server by the caller. Whether
     *                           the row exists is decided by the foreign key,
     *                           not by a read before the insert.
     * @param  Tenant  $tenant  Which tenant, and the query root its row is read
     *                          through so that an application's own tenant
     *                          model is honoured. Nothing else is read from it:
     *                          its state is read again under the lock below.
     *
     * @throws MembershipRefused when no membership was added.
     */
    public function add(int $identityId, Tenant $tenant): IdentityTenant
    {
        // `id`, not `getKey()`: the published model declares it as an int, which
        // is also what the refusal and the audit entries carry.
        $tenantId = $tenant->id;

        try {
            return $this->landlord()->transaction(
                function () use ($identityId, $tenant, $tenantId): IdentityTenant {
                    $this->assertTenantPermits($tenant, $tenantId);

                    $membership = new IdentityTenant;

                    // forceFill, not fill: the model is totally guarded, which
                    // is the state task T1 left it in deliberately, and this is
                    // the one greppable place that fills it — the shape
                    // CreateIdentity, CreateTenant and AuditLog all use.
                    $membership->forceFill([
                        'identity_id' => $identityId,
                        'tenant_id' => $tenantId,
                    ]);

                    $membership->save();

                    $this->audit->write(
                        action: self::AUDIT_ACTION_ADDED,
                        subjectType: self::AUDIT_SUBJECT,
                        subjectId: (string) $membership->id,
                        tenantId: $tenantId,
                        context: ['identity_id' => $identityId],
                    );

                    return $membership;
                },
            );
        } catch (MembershipRefused $refusal) {
            // Decided inside the transaction, audited outside it now that the
            // transaction has rolled back.
            $this->auditRefusal($identityId, $tenantId, $refusal->refusal);

            throw $refusal;
        } catch (QueryException $exception) {
            throw $this->refuse($exception, $identityId, $tenantId);
        }
    }

    /**
     * Read the tenant's row under a row lock and decide from that read.
     *
     * Called with the transaction already open, which is the whole point: a
     * locking read outside a transaction is released immediately and decides
     * nothing.
     *
     * @throws MembershipRefused
     */
    private function assertTenantPermits(Tenant $tenant, int $tenantId): void
    {
        // `lockForUpdate()` leads the chain, and that order is not cosmetic: the
        // Eloquent builder forwards it to the query builder through `__call`, so
        // reaching it on a builder is a dynamic call to a static method, which
        // the strict analysis rules refuse — the same reason `CreateIdentity`
        // calls `forEmail` statically. Called on the model, it is a static call
        // that returns a builder, and `$tenant::` rather than `Tenant::` so an
        // application's own tenant model is honoured.
        $current = $tenant::lockForUpdate()->whereKey($tenantId)->first();

        if (! $current instanceof Tenant) {
            throw MembershipRefused::tenantAbsent($tenantId);
        }

        if (! self::permits($current->state)) {
            throw MembershipRefused::tenantState($tenantId, $current->state);
        }
    }

    /**
     * Turn a database failure into a refusal, having audited it.
     *
     * The exception itself goes no further than this method. What leaves is a
     * sentence {@see MembershipRefused} writes plus `DriverDiagnosis`'s pair of
     * codes, and nothing is reported to the log: see the class docblock for why
     * the driver's own message does not leave this table's write path.
     */
    private function refuse(QueryException $exception, int $identityId, int $tenantId): MembershipRefused
    {
        $refusal = match (DriverDiagnosis::errorNumber($exception)) {
            // The row is looked up *after* the index has refused the insert, so
            // the operator is told which membership they collided with. Null is
            // the honest answer when that row has gone again in between, which
            // is a race rather than a state this can resolve.
            self::DUPLICATE_KEY => MembershipRefused::duplicateMembership(
                $identityId,
                $tenantId,
                $this->existingMembershipId($identityId, $tenantId),
            ),
            // With the tenant row read and locked inside this transaction, the
            // only parent row that can be missing is the identity.
            self::FOREIGN_KEY_MISSING => MembershipRefused::identityAbsent($identityId),
            default => MembershipRefused::writeFailed(DriverDiagnosis::of($exception)),
        };

        $this->auditRefusal($identityId, $tenantId, $refusal->refusal);

        return $refusal;
    }

    /**
     * Record a refusal, tolerating its own failure.
     *
     * The caller is about to throw the refusal it was given, and a landlord
     * database that cannot be reached must not replace that refusal with a
     * different exception — the operator would then be told the wrong thing. So
     * this reports and carries on, the shape `ChangeTenantState`,
     * `TenantWriteGate` and {@see CreateIdentity} use. A `QueryException` is
     * reported as its codes rather than as itself, for the reason in the class
     * docblock.
     *
     * @param  int|null  $identityId  Null when the address was well formed and
     *                                matched no identity, because then there is
     *                                no id to record and the address may not be
     *                                recorded instead.
     */
    private function auditRefusal(?int $identityId, int $tenantId, MembershipRefusal $refusal): void
    {
        try {
            $this->audit->write(
                action: self::AUDIT_ACTION_REFUSED,
                subjectType: self::AUDIT_SUBJECT,
                tenantId: $tenantId,
                context: [
                    'identity_id' => $identityId,
                    'refusal' => $refusal->value,
                ],
            );
        } catch (QueryException $exception) {
            report(DriverDiagnosis::of($exception));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The id of the membership that already joins this pair, if there is one.
     *
     * Only the id is selected: nothing here needs the row.
     */
    private function existingMembershipId(int $identityId, int $tenantId): ?int
    {
        $id = IdentityTenant::query()
            ->where('identity_id', $identityId)
            ->where('tenant_id', $tenantId)
            ->value('id');

        return is_int($id) ? $id : null;
    }

    private function landlord(): Connection
    {
        return $this->databaseManager->connection(LandlordMigrations::CONNECTION);
    }
}
