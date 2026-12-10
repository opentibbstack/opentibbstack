<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use Illuminate\Cache\Lock;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Enums\TenantStateChangeRefusal;
use OpenTibbStack\Core\Exceptions\TenantDatabaseUnusable;
use OpenTibbStack\Core\Exceptions\TenantStateChangeRefused;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Throwable;

/**
 * Moves one tenant from the state it is in to another, bringing its schema up to
 * date first when that is what the move needs (decision 0008, Phase 1
 * deliverables 7 and 8, task T11).
 *
 * Decision 0008's rules for coders: "State changes need a reason and are audited
 * centrally." This is the one code path that makes one, and
 * `OpenTibbStack\Core\Console\SetTenantStateCommand` is the terminal wrapper in
 * front of it. {@see TenantStateTransitions} decides *which* moves exist; this
 * makes one of them happen, in an order that cannot admit work behind a stale
 * schema.
 *
 * ## The state is read under the lock, and written under it
 *
 * The first thing {@see change()} does is read the tenant's row again, by id,
 * with the lock already held — because the model it was handed may be minutes
 * old. A console run resolves the tenant, prompts for a reason, and only then
 * takes the lock, so another operator can have moved that practice in between.
 * Every decision after that read uses the row rather than the model: the state
 * being left, whether that is a transition at all, whether the schema has to be
 * brought up to date, and the compare-and-set that writes the new state.
 *
 * Without it, a run could migrate a tenant it believed was `suspended` while the
 * row said `exited`, and only the compare-and-set at the end would stop the
 * write — after the DDL had already run in that practice's database. The
 * compare-and-set stays where it is: it is what makes the write atomic against a
 * change that lands while the migration is running.
 *
 * ## The order, and why it is an order rather than a comment
 *
 * The state is written **last**, and writing the state is the only thing that
 * admits work. Every admission point reads the landlord row for its own unit of
 * work and none of them caches it:
 *
 *  - a request, through `SubdomainTenantFinder` (one indexed read, memoised on
 *    the request object and nowhere else) and then `ResolveTenant`, which serves
 *    `active` and `read-only` and refuses the other two;
 *  - a queued job, through `MakeQueueTenantAware`, which loads the row per job
 *    and per retry, and `TenantJobGate`, which asks `TenantWorkStates`;
 *  - a scheduled or per-tenant run, through `TenantSelection` and then
 *    `TenantIteration`, which loads each tenant inside the loop.
 *
 * So while the migration below runs there is no request, no job and no scheduled
 * turn for this tenant: its state still refuses all three. There is no interval
 * in which the state serves work and the schema is behind.
 *
 * ## The one write a non-active tenant accepts
 *
 * {@see TenantMigrations} runs the tenant migrations inside the tenant's own
 * database while the row still holds its old state, through the write gate's
 * schema maintenance window — the one write path task T10 grants a tenant whose
 * state refuses writes, and the only one. This class does not open that window
 * and may not: `TenantMigrations` is its only opener and
 * `skeleton/tests/Architecture/TenantMaintenanceAllowlistTest.php` fails if a
 * second appears.
 *
 * ## The lock is a required argument
 *
 * `MigrationLock::KEY_TENANTS`, the key `ots:migrate-tenants` holds, is taken by
 * the caller and handed in. A required, non-nullable parameter is why there is no
 * path through this class that runs unlocked: a resume migrates a tenant
 * database, and `ots:migrate-tenants` may be migrating the same one. Taking it in
 * the command rather than here is what lets the command reuse
 * `HoldsMigrationLock`'s refusal and lock-lost wording instead of growing a
 * second copy of it.
 *
 * One tenant is one unit of work, so there is no refresh point inside it — the
 * lock is refreshed *between* units of work and never during one. A migration
 * slower than the whole lock TTL therefore loses the lock while it is still
 * running, so ownership is re-checked after the migration and before the state
 * is written, and a run that can no longer prove it was alone leaves the state
 * alone.
 *
 * ## How the migrator's output gets here without a console dependency
 *
 * `$output` is an `Illuminate\Console\OutputStyle` — a framework type, the same
 * one `TenantMigrations::runFor()` and `CreateTenant::create()` already take —
 * and it is passed straight through. This class names no
 * `OpenTibbStack\Core\Console\*` class and no `Illuminate\Console\Command`, so it
 * carries no dependency on the console layer and an automation caller passes
 * null. The one `Console` name here is `LandlordMigrations::CONNECTION`, which is
 * the landlord connection's name and not a console concern; `CreateTenant` reads
 * it the same way.
 *
 * ## What is audited
 *
 * Three actions, and the shape is the cross-connection pattern `AuditLog`
 * prescribes and `CreateTenant` uses. A move that migrates writes
 * `tenant.state_change_started` and commits it **before** the migration, because
 * the schema change is in a tenant database and the audit entry is in the
 * landlord database — two connections, two transactions, so there is no single
 * transaction that could carry both. A move that migrates nothing writes no
 * started entry: there is no cross-connection work to bracket, and decision 0007
 * already warns that audit tables grow quickly.
 *
 * The change itself and `tenant.state_changed` are written in **one landlord
 * transaction**, so neither lands without the other. Every refusal that got as
 * far as attempting something writes `tenant.state_change_failed`. A refusal that
 * attempted nothing — the two states are not a transition — writes nothing,
 * because nothing happened to record.
 *
 * Every entry carries the tenant id, the old state and the new state, and the
 * operator's reason in the encrypted `reason` column. None of them carries the
 * practice name (decision 0015), the database name, the MySQL account or
 * anything from a driver message (`AGENTS.md` rules 11 and 12).
 *
 * `writeTolerantly()` is deliberately not used: that allowlist is
 * `ots:migrate-landlord` alone and
 * `skeleton/tests/Architecture/TolerantAuditWriteAllowlistTest.php` fails if a
 * second caller appears. A state change whose entry cannot be written fails, and
 * inside one transaction it does.
 *
 * ## Reachable from core only
 *
 * Internal (decision 0014 section 3), which Deptrac reads as "reachable only
 * from core". An application's own automation therefore calls
 * `ots:set-tenant-state` rather than this class — the command is the reachable
 * entry point. Publishing a contract for it would freeze a Phase 1 shape for
 * state changes while tenant creation still has none, so it is not done here;
 * the MASTERPLAN open item about publishing the tenancy surface in Phase 6
 * covers this class with it.
 *
 * Not sealed: the failure tests substitute the migration step through the
 * container to prove the ordering and the rollback paths. There is no test-only
 * branch in this class.
 */
class ChangeTenantState
{
    /**
     * The audit actions this writes. Public because the tests, the audit viewer
     * (Phase 4) and the documentation all name them.
     */
    public const string AUDIT_ACTION_STARTED = 'tenant.state_change_started';

    public const string AUDIT_ACTION_CHANGED = 'tenant.state_changed';

    public const string AUDIT_ACTION_FAILED = 'tenant.state_change_failed';

    /**
     * The audit subject type: a kind of thing, not a class name.
     */
    public const string AUDIT_SUBJECT = 'tenant';

    /**
     * Where a refused move stopped, as the audit context records it.
     */
    public const string FAILED_AT_CONNECTION = 'connection';

    public const string FAILED_AT_MIGRATION = 'migration';

    public const string FAILED_AT_LOCK = 'lock';

    public const string FAILED_AT_WRITE = 'write';

    public function __construct(
        private readonly WritesAudit $audit,
        private readonly TenantMigrations $migrations,
        private readonly DatabaseManager $databaseManager,
    ) {}

    /**
     * Move a tenant to a state, or throw having left it in the state it was in.
     *
     * The tenant is handed in to say **which** tenant, and for nothing else. Its
     * state is read again here, under the lock the caller is holding, because the
     * model may have been loaded minutes ago: a console run prompts for a reason
     * and then takes a lock, and in that time another operator can have moved the
     * practice. Deciding from the model's own attributes would mean deciding from
     * a state that is no longer the tenant's, and — for a move that migrates —
     * running the migration before the compare-and-set finds out.
     *
     * @param  string  $reason  Why, as the operator gave it. Required by
     *                          decision 0008, stored encrypted, never printed
     *                          back and never put in a message.
     * @param  Lock  $lock  A held `MigrationLock::KEY_TENANTS`. Required, so
     *                      there is no unlocked path.
     * @param  OutputStyle|null  $output  Where the migrator writes, when the
     *                                    move migrates. Null outside a console.
     *
     * @throws TenantStateChangeRefused when the state was not changed.
     */
    public function change(
        Tenant $tenant,
        TenantState $to,
        string $reason,
        Lock $lock,
        ?OutputStyle $output = null,
    ): TenantStateChange {
        // `id`, not `getKey()`: the published model declares it as an int, which
        // is also what the exception and the audit entries carry. The id is the
        // one thing taken from the model the caller handed in.
        $id = $tenant->id;

        $current = $tenant->newQuery()->find($id);

        if (! $current instanceof Tenant) {
            // Nothing was attempted, so there is nothing to record — the same
            // reading a held migration lock and an impossible transition get.
            throw TenantStateChangeRefused::tenantGoneBeforeTheChange($id, $to);
        }

        // Everything from here reads the row as it is under the lock, never the
        // model the caller holds.
        $tenant = $current;
        $subdomain = $tenant->subdomain;
        $from = $tenant->state;

        if ($from === $to) {
            // Nothing to change, so nothing to audit and nothing to refuse. A
            // runbook step re-run costs one landlord read.
            return new TenantStateChange(
                id: $id,
                subdomain: $subdomain,
                from: $from,
                to: $to,
                refusal: TenantStateChangeRefusal::SameState,
            );
        }

        if (! TenantStateTransitions::permits($from, $to)) {
            // Nothing was attempted, so there is nothing to record. The same
            // reading the migration lock being held already gets.
            throw TenantStateChangeRefused::notATransition($id, $from, $to);
        }

        $migrations = TenantStateTransitions::requiresSchemaUpToDate($from, $to)
            ? $this->bringSchemaUpToDate($tenant, $id, $from, $to, $reason, $lock, $output)
            : 0;

        $this->write($tenant, $id, $from, $to, $reason, $migrations);

        return new TenantStateChange(
            id: $id,
            subdomain: $subdomain,
            from: $from,
            to: $to,
            migrations: $migrations,
        );
    }

    /**
     * Run the tenant's pending migrations while its row still holds the state it
     * is leaving, and say how many ran.
     *
     * The reachability probe is what separates a tenant whose database cannot be
     * reached from a migration that failed; without it the two arrive as the same
     * exception type and could only be told apart by guessing at a driver
     * SQLSTATE. Nothing is repaired either way: no database is created, no
     * account is created, no grant is issued, no tenant row is touched.
     *
     * @throws TenantStateChangeRefused
     */
    private function bringSchemaUpToDate(
        Tenant $tenant,
        int $id,
        TenantState $from,
        TenantState $to,
        string $reason,
        Lock $lock,
        ?OutputStyle $output,
    ): int {
        // Committed before the work, because the work is in a different database
        // from the audit log. An entry that said how this ended before it had
        // run would be an entry that can lie.
        $this->audit->write(
            action: self::AUDIT_ACTION_STARTED,
            subjectType: self::AUDIT_SUBJECT,
            subjectId: (string) $id,
            tenantId: $id,
            reason: $reason,
            context: ['old_state' => $from->value, 'new_state' => $to->value],
        );

        try {
            $this->migrations->assertReachable($tenant);
        } catch (TenantDatabaseUnusable|QueryException $exception) {
            // Reported, never rendered. A QueryException carries the statement
            // and its bindings, and a refused tenant row is a row this class
            // must not describe in detail either (AGENTS.md rules 11 and 12).
            report($exception);

            $this->auditFailure($id, $from, $to, $reason, TenantStateChangeRefusal::Unreachable, self::FAILED_AT_CONNECTION);

            throw TenantStateChangeRefused::unreachable($id, $from, $to);
        }

        try {
            $ran = $this->migrations->runFor($tenant, $output);
        } catch (Throwable $exception) {
            report($exception);

            $this->auditFailure($id, $from, $to, $reason, TenantStateChangeRefusal::MigrationFailed, self::FAILED_AT_MIGRATION);

            throw TenantStateChangeRefused::migrationFailed($id, $from, $to);
        }

        if (! $this->lockIsStillOurs($lock)) {
            $this->auditFailure($id, $from, $to, $reason, TenantStateChangeRefusal::LockLost, self::FAILED_AT_LOCK);

            throw TenantStateChangeRefused::lockLost($id, $from, $to);
        }

        return count($ran);
    }

    /**
     * Write the state and its audit entry, in one landlord transaction, and only
     * if the tenant is still in the state this move was decided from.
     *
     * The state read at the top of {@see change()} is not trusted a second time.
     * That read happened under the lock, but between it and this write a
     * migration may have taken minutes, and in that time the row can have been
     * deleted or moved by something else — another operator, or the tail of a
     * `CreateTenant` run. Writing anyway would apply a move that was decided
     * from a state the tenant is no longer in.
     *
     * So the write is a compare-and-set: one UPDATE whose WHERE carries the old
     * state, which MySQL decides atomically, and zero rows affected means the
     * tenant is not where this run left it. A locking read followed by a write
     * would do the same job in two statements and could only be as good as the
     * transaction around it; this cannot be got wrong.
     *
     * The query builder is used rather than `forceFill()` and `save()` for the
     * one reason that matters here: `save()` cannot express "only if the state
     * is still this". `tenants` is not a protected table, so neither statement
     * needs a statement policy bypass, and the value written is the enum's
     * backed value, which is what the column holds.
     *
     * The caller's own model instance is deliberately **not** updated: it is
     * stale the moment this returns, and the returned
     * {@see TenantStateChange} is what says where the tenant ended up.
     *
     * @throws TenantStateChangeRefused
     */
    private function write(
        Tenant $tenant,
        int $id,
        TenantState $from,
        TenantState $to,
        string $reason,
        int $migrations,
    ): void {
        try {
            $this->landlord()->transaction(function () use ($tenant, $id, $from, $to, $reason, $migrations): void {
                $written = $tenant->newQuery()
                    ->where('id', $id)
                    ->where('state', $from->value)
                    ->update(['state' => $to->value]);

                if ($written === 0) {
                    throw $this->whyNothingWasWritten($tenant, $id, $from, $to);
                }

                $this->audit->write(
                    action: self::AUDIT_ACTION_CHANGED,
                    subjectType: self::AUDIT_SUBJECT,
                    subjectId: (string) $id,
                    tenantId: $id,
                    reason: $reason,
                    context: [
                        'old_state' => $from->value,
                        'new_state' => $to->value,
                        'migrations' => $migrations,
                    ],
                );
            });
        } catch (TenantStateChangeRefused $refusal) {
            // Audited outside the transaction that has just rolled back, or the
            // entry would roll back with it.
            $this->auditFailure($id, $from, $to, $reason, $refusal->reason, self::FAILED_AT_WRITE);

            throw $refusal;
        }
    }

    /**
     * Which refusal a compare-and-set that changed nothing means.
     *
     * Two things make an UPDATE whose WHERE names the old state affect no rows:
     * the row is gone, or it is in a different state. One read says which, and
     * it is a read rather than a guess so that the operator is told the truth
     * about a tenant they are about to look at.
     *
     * If the row changes again between the UPDATE and this read, the answer
     * names the state it found. Either way nothing was written and the refusal
     * is of the same kind, so the race costs a word in a message and nothing
     * else.
     */
    private function whyNothingWasWritten(
        Tenant $tenant,
        int $id,
        TenantState $from,
        TenantState $to,
    ): TenantStateChangeRefused {
        $found = $tenant->newQuery()->find($id);

        if (! $found instanceof Tenant) {
            return TenantStateChangeRefused::tenantGone($id, $from, $to);
        }

        return TenantStateChangeRefused::stateChangedUnderUs($id, $from, $found->state, $to);
    }

    /**
     * Record a refusal, tolerating its own failure.
     *
     * The caller is about to throw the refusal it was given, and a landlord
     * database that cannot be reached must not replace that refusal with a
     * different exception — the operator would then be told the wrong thing
     * about a tenant whose schema may already have changed. So this reports and
     * carries on, the same shape `TenantJobGate` and `TenantWriteGate` use.
     */
    private function auditFailure(
        int $id,
        TenantState $from,
        TenantState $to,
        string $reason,
        TenantStateChangeRefusal $refusal,
        string $failedAt,
    ): void {
        try {
            $this->audit->write(
                action: self::AUDIT_ACTION_FAILED,
                subjectType: self::AUDIT_SUBJECT,
                subjectId: (string) $id,
                tenantId: $id,
                reason: $reason,
                context: [
                    'old_state' => $from->value,
                    'new_state' => $to->value,
                    'refusal' => $refusal->value,
                    'failed_at' => $failedAt,
                ],
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Whether the migration lock is still ours, refreshed for another full TTL.
     *
     * A Redis failure is also false: the run cannot prove it still holds the
     * lock, so it must behave as though it does not. The same reading
     * `HoldsMigrationLock` takes between tenants.
     */
    private function lockIsStillOurs(Lock $lock): bool
    {
        try {
            return $lock->refresh();
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    private function landlord(): Connection
    {
        return $this->databaseManager->connection(LandlordMigrations::CONNECTION);
    }
}
