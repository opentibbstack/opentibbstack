<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Console;

use Illuminate\Cache\Lock;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Exceptions\TenantDatabaseUnusable;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantMigrations;
use Spatie\Multitenancy\Contracts\IsTenant;
use Throwable;

/**
 * Runs the tenant migrations in every tenant's own database (Phase 1
 * deliverable 4, task T3a).
 *
 * `TenantMigrations` (task T6) migrates one tenant. This is the command that
 * iterates them, which is what decision 0003 means by "schema changes run once
 * per tenant, so migrations must be safe to run across many databases and
 * resumable". Laravel's own `migrate` is blocked in OTS and spatie's
 * `MigrateTenantAction` is unusable because it calls it.
 *
 * ## Which tenants, by state
 *
 * Default: `active` and `read-only`. `suspended` and `exited` are opt-in with
 * `--state`, never refused.
 *
 * Decision 0008 names the four states and says data is kept in all of them. It
 * does not say whether a schema change runs in a given state, so this default
 * is a build choice, recorded here and in `skeleton/README.md`:
 *
 *  - `read-only` refuses every state-changing *request* (decision 0008). A
 *    migration is operator maintenance, not a request, and a read-only
 *    practice still has to be able to read its records, which means its schema
 *    has to match the code serving them.
 *  - `suspended` is excluded for two reasons. `CreateTenant` holds a tenant
 *    suspended for the whole of its work and flips it to `active` last, so a
 *    default that included suspended could put a second migrator inside a
 *    database that is being created right now. And every creation that failed
 *    from the `CREATE DATABASE` step onward leaves a suspended row whose
 *    database is empty and whose account may not exist, so including them would
 *    make failure the normal output of a healthy run.
 *  - `exited` has no access except the platform admin's exit tools (decision
 *    0008), and `--state=exited` is how an operator says this is one of them.
 *
 * The cost is schema drift: a tenant suspended for non-payment comes back
 * behind the code, and must be migrated before it serves requests. That is a
 * state-command concern (task T11), not this command's.
 *
 * Naming a tenant with `--tenant` selects it **whatever its state**, because
 * naming one tenant is explicit intent. Only `id` and `subdomain` match — the
 * same two fields `multitenancy.tenant_artisan_search_fields` allows, for the
 * reason that file gives: every other column is a credential, infrastructure,
 * or a status word that would select many tenants at once. `name` is never
 * matched and never printed (decision 0015).
 *
 * ## Unreachable is not the same as failed, and is never repaired
 *
 * Before migrating a tenant, `TenantMigrations::assertReachable()` proves that
 * tenant's own MySQL account can reach that tenant's own database. A failure
 * there — a refused tenant row (`TenantDatabaseUnusable`) or a driver that
 * cannot connect — is reported as `unreachable`; a failure in the migration
 * that follows is reported as `failed`. Without the probe the two arrive as the
 * same exception type and could only be told apart by guessing at a SQLSTATE.
 *
 * Nothing is repaired: no database is created, no account is created, no grant
 * is issued, no tenant row is touched. The orphan detector (task T6a) is what
 * reports what a failed creation left behind.
 *
 * ## One tenant failing does not stop the rest
 *
 * The run continues by default, so one practice's broken migration cannot leave
 * the others behind code that is already deployed, and exits non-zero if any
 * tenant failed or was unreachable. `--stop-on-failure` is the other
 * behaviour, for a migration that is not trusted yet.
 *
 * A re-run is the recovery: the migrator skips what each tenant's own
 * `migrations` table records, so a re-run picks up only that tenant's pending
 * migrations. The one case a re-run does not fix is a single migration that
 * failed halfway: MySQL does not roll back DDL, the migration is not recorded,
 * so it runs again from the top against a database that already holds half of
 * it and fails again. That is a human's job, not an automated one.
 *
 * ## What is printed
 *
 * `id`, `subdomain`, outcome, and how many migrations ran. Never the practice
 * name (decision 0015), never the database name, the MySQL account or anything
 * from the password (`AGENTS.md` rules 11 and 12), and never the driver's own
 * message: a `QueryException` carries the statement and its bindings. Failures
 * go to the application log through `report()`, exactly as
 * `MigrateLandlordCommand` and `CreateTenant` do it.
 *
 * ## No tenant is left current
 *
 * This is the long-lived process the MASTERPLAN open item warns about: a tenant
 * stays current after its work ends because `ResolveTenant` has no terminate
 * step, and the fix lands in task T9. So every iteration forgets its tenant in
 * a `finally` on top of the one inside `TenantMigrations`, and `handle()`
 * forgets again around the whole run. A tenant must never survive into the next
 * iteration.
 *
 * ## The lock is mandatory and platform-wide
 *
 * The run holds `MigrationLock::KEY_TENANTS` from before the selection query
 * until after the last tenant, and there is no flag to run without it (task
 * T8). Laravel's `Isolatable` and its `--isolated` option are gone: that lock
 * was opt-in, and it sat on whatever the cache store happened to be, which on
 * one app server is a file on that server's disk. Two app servers, or one
 * operator who forgot the flag, could therefore both migrate the same tenant
 * database — and the migrator cannot tell: both runs see the same migration
 * pending, and MySQL does not roll back DDL.
 *
 * Ownership is re-checked before every tenant, which also refreshes the key for
 * another full TTL. A check that fails means the lock expired and another run
 * holds it now, so this run stops where it is, prints what it got through and
 * exits non-zero. It never carries on unlocked, and it repairs nothing.
 *
 * Redis unreachable is a refusal, not a fallback: nothing is migrated and the
 * exit code is 1. A migration run with no lock is the defect this closed.
 *
 * ## Iteration is deliberately the simplest thing that works
 *
 * Ids are selected once, then each tenant is loaded on its own, so no landlord
 * cursor stays open across a migration run. There is no iteration helper, no
 * parallelism and no resume checkpoint here: task T9 owns the tenant-iteration
 * helper, and publishing one now would publish a contract T9 has to change
 * (decision 0014). When T9 lands it replaces `selectedTenantIds()` and the loop
 * body stays as it is.
 */
final class MigrateTenantsCommand extends Command
{
    use ConfirmableTrait;
    use HoldsMigrationLock;

    /**
     * The audit actions this writes. Public because the tests, the audit viewer
     * (Phase 4) and the documentation all name them.
     */
    public const string AUDIT_ACTION_MIGRATED = 'tenant.migrated';

    public const string AUDIT_ACTION_FAILED = 'tenant.migration_failed';

    /**
     * The audit subject type: a kind of thing, not a class name.
     */
    public const string AUDIT_SUBJECT = 'tenant';

    /**
     * The outcomes one tenant can have, as they are printed and as the tests
     * name them.
     *
     * Strings on the command rather than a published enum: an outcome is this
     * command's report of its own run, not surface another package reads, and
     * `OpenTibbStack\Core\Enums` is published (decision 0014 section 2).
     */
    public const string OUTCOME_MIGRATED = 'migrated';

    public const string OUTCOME_UP_TO_DATE = 'up to date';

    public const string OUTCOME_PRETENDED = 'pretended';

    public const string OUTCOME_UNREACHABLE = 'unreachable';

    public const string OUTCOME_FAILED = 'failed';

    /**
     * Where a tenant's run stopped, as the audit context records it.
     */
    public const string FAILED_AT_CONNECTION = 'connection';

    public const string FAILED_AT_MIGRATION = 'migration';

    protected $signature = 'ots:migrate-tenants
        {--tenant=* : One tenant, by id or subdomain. Repeatable. Selects that tenant whatever its state}
        {--state=* : Run on these states instead of the default (active, read-only)}
        {--force : Run without the production confirmation prompt}
        {--pretend : Print the SQL instead of running it}
        {--step : Record each migration in its own batch, so it can be rolled back on its own}
        {--stop-on-failure : Stop at the first tenant that fails instead of continuing}';

    protected $description = 'Run the tenant migrations in each tenant\'s own database';

    /**
     * The states a tenant is migrated in when nothing is asked for. See the
     * class docblock for why these two and not the other two.
     *
     * @return list<TenantState>
     */
    public static function defaultStates(): array
    {
        return [TenantState::Active, TenantState::ReadOnly];
    }

    public function handle(
        TenantMigrations $migrations,
        WritesAudit $audit,
        IsTenant $prototype,
        MigrationLock $locks,
    ): int {
        if (! $prototype instanceof Tenant) {
            // TenancyServiceProvider::boot() already refuses a configured model
            // that is not this one or a subclass of it, so reaching this means
            // a tenant model was bound past the configuration.
            $this->components->error(sprintf(
                'The configured tenant model [%s] is not the OTS landlord tenant model, so this command cannot '
                .'read a tenant\'s state or its database (decision 0003).',
                $prototype::class,
            ));

            return self::FAILURE;
        }

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        // The lock before the selection, not after it: the selection is a
        // landlord query whose answer this run then acts on, and two runs that
        // both read the list before either locked would each think they were
        // alone.
        $lock = $this->takeMigrationLock($locks, MigrationLock::KEY_TENANTS);

        if ($lock === null) {
            // The refusal has been printed. No tenant was touched.
            return self::FAILURE;
        }

        try {
            $ids = $this->selectedTenantIds($prototype);

            if ($ids === null) {
                // The refusal has already been printed by whichever step
                // refused.
                return self::FAILURE;
            }

            if ($ids === []) {
                $this->components->info('No tenant matched, so nothing was migrated.');

                return self::SUCCESS;
            }

            return $this->migrateEach($ids, $prototype, $migrations, $audit, $lock, $locks);
        } finally {
            // The outer guarantee, on top of the per-iteration forget below and
            // the one inside TenantMigrations. A process that ran this command
            // does not carry on with a tenant attached to it.
            Tenant::forgetCurrent();

            $this->releaseMigrationLock($lock, $locks, MigrationLock::KEY_TENANTS);
        }
    }

    /**
     * Run each tenant in turn, reporting as it goes.
     *
     * @param  list<int>  $ids
     */
    private function migrateEach(
        array $ids,
        Tenant $prototype,
        TenantMigrations $migrations,
        WritesAudit $audit,
        Lock $lock,
        MigrationLock $locks,
    ): int {
        /** @var list<array{0: string, 1: string, 2: string, 3: string}> $rows */
        $rows = [];

        $options = [
            'pretend' => $this->option('pretend') === true,
            'step' => $this->option('step') === true,
        ];

        $failed = false;
        $stopped = false;
        $lockLost = false;
        $done = 0;

        foreach ($ids as $id) {
            // Before each tenant, including the first: the lock was taken before
            // the selection query, and on a platform with many tenants that
            // query and the confirmation prompt are themselves time. A refusal
            // here means the lock expired and another run has it, so this run
            // stops rather than migrate a database that run is also migrating.
            if (! $this->migrationLockIsStillOurs($lock)) {
                $lockLost = true;
                $failed = true;

                break;
            }

            $tenant = $prototype->newQuery()->find($id);

            if (! $tenant instanceof Tenant) {
                // The row went between selecting the ids and loading it. Not a
                // failure of anything this command did, and not something to
                // invent a state for.
                $this->components->warn("Tenant [{$id}] is no longer there, so it was not migrated.");

                continue;
            }

            try {
                $result = $this->migrateOne($tenant, $migrations, $options);
            } finally {
                // Between iterations, no tenant is current. TenantMigrations
                // forgets in its own finally; this is what holds if a future
                // change to it does not.
                Tenant::forgetCurrent();
            }

            $rows[] = [
                (string) $tenant->id,
                $tenant->subdomain,
                $result['outcome'],
                (string) $result['migrations'],
            ];

            $done++;

            if (! $this->auditOne($audit, $tenant, $result)) {
                $failed = true;
            }

            if ($result['outcome'] === self::OUTCOME_UNREACHABLE || $result['outcome'] === self::OUTCOME_FAILED) {
                $failed = true;

                if ($this->option('stop-on-failure') === true) {
                    $stopped = true;

                    break;
                }
            }
        }

        $this->table(['Tenant', 'Subdomain', 'Outcome', 'Migrations'], $rows);

        if ($stopped) {
            $this->components->warn(
                'Stopped at the first tenant that failed, because --stop-on-failure was passed. The tenants '
                .'after it were not migrated.',
            );
        }

        if ($lockLost) {
            $this->components->error($this->lockLostMessage($locks, MigrationLock::KEY_TENANTS, $done));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Migrate one tenant, and say what happened.
     *
     * The reachability probe is what separates `unreachable` from `failed`; see
     * the class docblock and `TenantMigrations::assertReachable()`.
     *
     * @param  array<string, mixed>  $options
     * @return array{outcome: string, migrations: int, failed_at: string|null}
     */
    private function migrateOne(Tenant $tenant, TenantMigrations $migrations, array $options): array
    {
        try {
            $migrations->assertReachable($tenant);
        } catch (TenantDatabaseUnusable|QueryException $exception) {
            // Reported, never rendered. A QueryException carries the statement
            // and its bindings, and a refused tenant row is a row this command
            // must not describe in detail either (AGENTS.md rules 11 and 12).
            report($exception);

            $this->components->error(sprintf(
                'Tenant [%d] at [%s] could not be reached with its own MySQL account, so it was not migrated. '
                .'Nothing was created, dropped or repaired. See the application log.',
                $tenant->id,
                $tenant->subdomain,
            ));

            return ['outcome' => self::OUTCOME_UNREACHABLE, 'migrations' => 0, 'failed_at' => self::FAILED_AT_CONNECTION];
        }

        try {
            $ran = $migrations->runFor($tenant, $this->output, $options);
        } catch (Throwable $exception) {
            report($exception);

            $this->components->error(sprintf(
                'A tenant migration failed for tenant [%d] at [%s]. MySQL does not roll back schema changes, so '
                .'whatever that migration had already done is still there, in that one database. See the '
                .'application log.',
                $tenant->id,
                $tenant->subdomain,
            ));

            return ['outcome' => self::OUTCOME_FAILED, 'migrations' => 0, 'failed_at' => self::FAILED_AT_MIGRATION];
        }

        if ($this->option('pretend') === true) {
            return ['outcome' => self::OUTCOME_PRETENDED, 'migrations' => count($ran), 'failed_at' => null];
        }

        return $ran === []
            ? ['outcome' => self::OUTCOME_UP_TO_DATE, 'migrations' => 0, 'failed_at' => null]
            : ['outcome' => self::OUTCOME_MIGRATED, 'migrations' => count($ran), 'failed_at' => null];
    }

    /**
     * Record what happened to one tenant, if there is anything to record.
     *
     * Per tenant, not per run: the tenant is the thing that changed, and an
     * entry saying "47 tenants migrated" answers none of the questions the
     * audit log exists to answer.
     *
     * Two things about these writes are the same as `ots:migrate-landlord`'s,
     * and for the same reasons. They are **outside any transaction and after
     * the fact**, because MySQL does not roll back DDL and because the schema
     * change is in a tenant database while the audit log is in the landlord
     * database — two connections, two transactions, which is exactly the shape
     * `AuditLog` prescribes for the tenant side. And a run that changed nothing
     * is not audited: a `--pretend` run, and a tenant with nothing pending,
     * both leave the log alone (decision 0007 already warns audit tables grow
     * quickly).
     *
     * `writeTolerantly()` is not used and must not be: the allowlist is
     * `MigrateLandlordCommand` alone, and
     * `tests/Architecture/TolerantAuditWriteAllowlistTest.php` fails if a second
     * caller appears. So a failed audit write is caught here, reported, and
     * makes the run exit non-zero — a schema change that nothing recorded is
     * serious — while the remaining tenants still get their turn.
     *
     * @param  array{outcome: string, migrations: int, failed_at: string|null}  $result
     * @return bool False when the entry could not be written.
     */
    private function auditOne(WritesAudit $audit, Tenant $tenant, array $result): bool
    {
        $context = match ($result['outcome']) {
            self::OUTCOME_MIGRATED => [
                'migrations' => $result['migrations'],
                'step' => $this->option('step') === true,
            ],
            self::OUTCOME_UNREACHABLE, self::OUTCOME_FAILED => [
                'failed_at' => $result['failed_at'],
            ],
            default => null,
        };

        if ($context === null) {
            return true;
        }

        $action = $result['outcome'] === self::OUTCOME_MIGRATED
            ? self::AUDIT_ACTION_MIGRATED
            : self::AUDIT_ACTION_FAILED;

        try {
            $audit->write(
                action: $action,
                subjectType: self::AUDIT_SUBJECT,
                subjectId: (string) $tenant->id,
                tenantId: $tenant->id,
                context: $context,
            );
        } catch (Throwable $exception) {
            report($exception);

            $this->components->error(sprintf(
                'Tenant [%d] was recorded as [%s] by this run, but the audit entry could not be written, so the '
                .'central log does not say so. See the application log.',
                $tenant->id,
                $result['outcome'],
            ));

            return false;
        }

        return true;
    }

    /**
     * The ids of the tenants this run covers, in id order.
     *
     * Ids rather than models, and read in one query: a cursor held open across
     * a migration run would keep a landlord connection busy for as long as the
     * slowest tenant takes. Tenants number in the hundreds (decision 0015), so
     * loading each one on its own afterwards costs nothing worth optimising.
     *
     * @return list<int>|null Null when the selection was refused, in which case
     *                        the reason has already been printed.
     */
    private function selectedTenantIds(Tenant $prototype): ?array
    {
        $named = $this->namedTenants();

        if ($named !== []) {
            return $this->idsForNamedTenants($prototype, $named);
        }

        $states = $this->selectedStates();

        if ($states === null) {
            return null;
        }

        /** @var list<int> $ids */
        $ids = $prototype->newQuery()
            ->where(static function (Builder $query) use ($states): void {
                foreach ($states as $index => $state) {
                    $index === 0
                        ? $query->where('state', $state->value)
                        : $query->orWhere('state', $state->value);
                }
            })
            ->pluck('id')
            ->all();

        // Sorted here rather than in SQL. Ids are the primary key, so this is
        // the same order either way, and the landlord query stays to the
        // builder methods the architecture checks allow.
        sort($ids);

        $this->components->info(sprintf(
            'Selected %d tenant(s) in state(s): %s.',
            count($ids),
            implode(', ', array_map(static fn (TenantState $state): string => $state->value, $states)),
        ));

        return $ids;
    }

    /**
     * Resolve each `--tenant` value to one tenant id, by id or by subdomain.
     *
     * A value that matches nothing refuses the whole run rather than being
     * skipped quietly: an operator who named a tenant meant that tenant, and a
     * typo in a subdomain must not look like a successful run.
     *
     * @param  list<string>  $named
     * @return list<int>|null Null when a value matched no tenant.
     */
    private function idsForNamedTenants(Tenant $prototype, array $named): ?array
    {
        $ids = [];

        foreach ($named as $value) {
            $tenant = $prototype->newQuery()
                ->where(static function (Builder $query) use ($value): void {
                    $query->where('subdomain', $value);

                    // Only when the value could be an id at all. A subdomain is
                    // never all digits — SubdomainRules requires a letter first
                    // — so the two fields cannot both match one value.
                    if (ctype_digit($value)) {
                        $query->orWhere('id', (int) $value);
                    }
                })
                ->first();

            if (! $tenant instanceof Tenant) {
                $this->components->error(sprintf(
                    'No tenant matches [%s]. A tenant is named by its id or its subdomain, and by nothing else '
                    .'(decision 0015). Nothing was migrated.',
                    $value,
                ));

                return null;
            }

            if (! in_array($tenant->id, $ids, true)) {
                $ids[] = $tenant->id;
            }
        }

        sort($ids);

        $this->components->info(sprintf(
            'Selected %d named tenant(s), whatever their state.',
            count($ids),
        ));

        return $ids;
    }

    /**
     * The `--tenant` values, as strings.
     *
     * @return list<string>
     */
    private function namedTenants(): array
    {
        $named = [];

        foreach ($this->option('tenant') as $value) {
            if (is_string($value) && $value !== '') {
                $named[] = $value;
            }
        }

        return $named;
    }

    /**
     * The states this run covers.
     *
     * @return list<TenantState>|null Null when a value is not one of the four
     *                                states.
     */
    private function selectedStates(): ?array
    {
        $values = $this->option('state');

        if ($values === []) {
            return self::defaultStates();
        }

        $states = [];

        foreach ($values as $value) {
            $state = is_string($value) ? TenantState::tryFrom($value) : null;

            if ($state === null) {
                $this->components->error(sprintf(
                    'There is no tenant state [%s]. The states are: %s (decision 0008). Nothing was migrated.',
                    is_string($value) ? $value : get_debug_type($value),
                    implode(', ', array_map(
                        static fn (TenantState $known): string => $known->value,
                        TenantState::cases(),
                    )),
                ));

                return null;
            }

            if (! in_array($state, $states, true)) {
                $states[] = $state;
            }
        }

        return $states;
    }
}
