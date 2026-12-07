<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Audit\AuditLog;
use OpenTibbStack\Core\Database\StatementPolicy;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;

/**
 * Runs the landlord migrations, and only those, on the landlord connection.
 *
 * Laravel's own migrate commands are disabled in OTS (see
 * BlockedLaravelDatabaseCommand) because they take the default connection and
 * the whole migrations directory, which in a one-database-per-tenant app is
 * the wrong thing by default.
 *
 * A successful run that changed the landlord schema is audited (AGENTS.md rule
 * 18). Two things about that write are unusual, and both are deliberate:
 *
 *  - it is outside the migration bypass and outside any transaction. MySQL DDL
 *    is not transactional, so wrapping the two together would promise an
 *    atomicity the database cannot give. The entry therefore records a run that
 *    has already happened, which is the honest shape for this one action; every
 *    other audited landlord change shares a transaction with its entry (see
 *    AuditLog).
 *  - it is the one caller in the repository allowed to tolerate a failed audit
 *    write, and only the one failure where the audit table does not exist yet —
 *    which is exactly the run that creates it. Any other database failure makes
 *    this command exit non-zero, because then a schema change has happened with
 *    nothing recording it.
 *
 * ## The lock
 *
 * It holds the platform-wide lock `MigrationLock::KEY_LANDLORD` for the whole
 * run, mandatorily and with no flag (task T8). Laravel's `Isolatable` and its
 * `--isolated` option are gone: that lock was opt-in and sat on whatever the
 * cache store happened to be, which on one app server is a file. Two
 * deployments running at once would otherwise both see the same landlord
 * migration pending and both run it, and MySQL does not roll back DDL.
 *
 * There is no refresh here, unlike `ots:migrate-tenants`: this run is one unit
 * of work, not a loop, so there is no point in it at which to check ownership.
 * A landlord migration that outlives the TTL therefore finishes without holding
 * the lock any more. The lock still has to carry a TTL — otherwise a crashed run
 * blocks every later deployment forever — so the trade is deliberate, and
 * `OTS_MIGRATION_LOCK_TTL` is what a platform with a very slow landlord
 * migration raises.
 */
final class MigrateLandlordCommand extends Command
{
    use ConfirmableTrait;
    use HoldsMigrationLock;

    /**
     * The action name recorded for a run that changed the landlord schema.
     */
    public const string AUDIT_ACTION = 'landlord.migrated';

    protected $signature = 'ots:migrate-landlord
        {--force : Run without the production confirmation prompt}
        {--pretend : Print the SQL instead of running it}
        {--step : Record each migration in its own batch, so it can be rolled back on its own}';

    protected $description = 'Run the landlord migrations on the landlord connection';

    public function handle(
        Migrator $migrator,
        Application $app,
        StatementPolicy $policy,
        AuditLog $audit,
        MigrationLock $locks,
    ): int {
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $lock = $this->takeMigrationLock($locks, MigrationLock::KEY_LANDLORD);

        if ($lock === null) {
            // The refusal has been printed. Nothing ran.
            return self::FAILURE;
        }

        try {
            $path = LandlordMigrations::path($app);

            $ran = LandlordMigrations::using($migrator, $this->output, $policy, fn (): array => $migrator->run([$path], [
                'pretend' => $this->option('pretend'),
                'step' => $this->option('step'),
            ]));

            return $this->audit($audit, $ran);
        } finally {
            $this->releaseMigrationLock($lock, $locks, MigrationLock::KEY_LANDLORD);
        }
    }

    /**
     * Record the run, if there was anything to record.
     *
     * A --pretend run changed nothing and a run with nothing pending changed
     * nothing, and an audit log that fills up with entries saying "no change"
     * is harder to read for no gain. Decision 0007 already warns that audit
     * tables grow quickly.
     *
     * @param  array<string>  $ran  The migrations that ran, as the migrator
     *                              reported them.
     */
    private function audit(AuditLog $audit, array $ran): int
    {
        if ($ran === [] || $this->option('pretend') === true) {
            return self::SUCCESS;
        }

        try {
            $written = $audit->writeTolerantly(
                action: self::AUDIT_ACTION,
                subjectType: 'landlord-database',
                tenantId: null,
                context: [
                    'migrations' => count($ran),
                    'step' => $this->option('step') === true,
                ],
            );
        } catch (QueryException $exception) {
            // The schema has changed and nothing recorded it. The message is
            // not printed and the exception is not rendered: a query exception
            // carries the statement and its bindings, and this statement's
            // bindings are an audit entry (AGENTS.md rule 11). It is reported
            // through the application's handler, which is configured to keep
            // that out of anywhere it should not be.
            report($exception);

            $this->error(sprintf(
                'The landlord migrations ran, but the audit entry could not be written (SQLSTATE %s). The '
                .'schema change is not recorded. See the application log.',
                (string) $exception->getCode(),
            ));

            return self::FAILURE;
        }

        if (! $written) {
            // The bootstrap case: an installation whose landlord migration
            // folder has no audit table in it yet. There is nowhere to write
            // the entry, so the run reports it and succeeds.
            $this->warn(sprintf(
                'The landlord migrations ran, but [%s] does not exist, so the run was not audited.',
                AuditEntry::TABLE,
            ));
        }

        return self::SUCCESS;
    }
}
