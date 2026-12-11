<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Console;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Database\ProvisioningConnection;
use OpenTibbStack\Core\Database\TenantObjectInventory;
use OpenTibbStack\Core\Enums\TenantCreationStep;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use OpenTibbStack\Core\Tenancy\OrphanReport;
use OpenTibbStack\Core\Tenancy\TenantNames;
use RuntimeException;
use Spatie\Multitenancy\Contracts\IsTenant;
use Throwable;

/**
 * Reports what failed or interrupted tenant creation left behind (Phase 1
 * deliverable 4, task T6a).
 *
 * `CreateTenant` documents what a failure leaves: the tenant row stays
 * `suspended` and is never deleted, the rollback removes the account and any
 * half-migrated tables if it can, and **the database is left in place, empty**,
 * because `DROP DATABASE` is refused on every guarded connection under every
 * bypass purpose but the test harness's throwaway-database teardown (task
 * T-A1, task T9b) and no code path deletes a tenant database (decision 0008).
 * This command is how an operator sees that.
 *
 * ## It repairs nothing, and that is not a limitation
 *
 * No `CREATE`, no `DROP`, no `GRANT`, no `ALTER`. No write to the `tenants`
 * table, no state change, no tenant made current, no tenant account
 * authenticated as. Three `SELECT`s against the MySQL catalogue
 * (`TenantObjectInventory`), one read of the `tenants` table and, for one
 * finding only, a read of the landlord audit log.
 *
 * Cleanup is a separate decision. Removing an orphan means dropping a database,
 * which decision 0008 forbids any code path from doing, so it stays a human
 * job with a proposal behind it (MASTERPLAN open items, Phase 8).
 *
 * ## No audit entry is written
 *
 * `AGENTS.md` rule 18 lists the actions that must be audited — creates,
 * updates, deletes, logins, permission changes, impersonation, exports,
 * break-glass — and rule 19 adds reads of *patient* data. This command does
 * none of them: it changes nothing and reads no tenant data. An entry per run
 * would add rows to an append-only table for a command an operator may put on a
 * schedule, and decision 0007 already warns that audit tables grow quickly.
 * `ots:migrate-landlord-status`, the other read-only command, writes no entry
 * either.
 *
 * It does *read* the audit log, for `suspended_complete` only. Reads of the
 * central log are not themselves audited in Phase 1.
 *
 * ## It runs on the provisioning credential
 *
 * See `TenantObjectInventory` for why the landlord connection cannot answer
 * this question. The consequence is that this is an operator command on a box
 * that holds the provisioning credential, which `skeleton/README.md` requires
 * never to be the web request environment.
 *
 * The account half needs one grant beyond what provisioning already needs:
 * `SELECT (User, Host) ON mysql.user`. Without it the run **exits 2 and names
 * `--skip-accounts`**, rather than reporting a clean account axis. Exit 0 never
 * means "partly checked" unless the operator asked for that.
 *
 * ## What is printed
 *
 * A tenant by `id` and `subdomain`; a database and an account by name, which
 * decision 0015 lists as plain infrastructure metadata and which are the only
 * identity a leftover with no row has. Every one of those names is pattern
 * checked on the way out (see `OrphanFinding`). Never the practice name, never
 * anything from `db_password` — the column is not even selected — and never a
 * driver message, which carries the statement and its bindings. Failures go to
 * the application log through `report()`.
 */
final class TenantOrphansCommand extends Command
{
    /**
     * The check could not be completed, so neither 0 nor 1 would be true.
     */
    public const int INCOMPLETE = 2;

    /**
     * The grant the account axis needs, named in the refusal so an operator is
     * told what to set.
     */
    public const string ACCOUNT_GRANT = 'GRANT SELECT (User, Host) ON mysql.user';

    protected $signature = 'ots:tenant-orphans
        {--json : Print one JSON document instead of the table}
        {--skip-accounts : Do not read the MySQL accounts; the account axis is reported as not checked}';

    protected $description = 'Report what a failed or interrupted tenant creation left behind. Repairs nothing';

    public function handle(
        TenantNames $names,
        TenantObjectInventory $inventory,
        Repository $config,
        IsTenant $prototype,
    ): int {
        if (! $prototype instanceof Tenant) {
            // TenancyServiceProvider::boot() already refuses a configured model
            // that is not this one or a subclass of it, so reaching this means
            // a tenant model was bound past the configuration.
            $this->components->error(sprintf(
                'The configured tenant model [%s] is not the OTS landlord tenant model, so this command cannot '
                .'read a tenant\'s database or its state (decision 0003). Nothing was checked.',
                $prototype::class,
            ));

            return self::INCOMPLETE;
        }

        $migrationsTable = self::migrationsTableIn($config);

        if ($migrationsTable === null) {
            $this->components->error(
                'The migration repository table is not configured at [database.migrations], so this command '
                .'cannot tell a migrated tenant database from a half-migrated one. Nothing was checked.',
            );

            return self::INCOMPLETE;
        }

        $like = TenantObjectInventory::likeFor(TenantNames::PREFIX, $names->suffix);

        try {
            $rows = self::rows($prototype);
            $schemas = $inventory->schemas();
            $tables = $inventory->tablesBySchema($like);
        } catch (RuntimeException $exception) {
            // One catch, because the configuration refusal and the driver
            // failure both arrive as a RuntimeException: `ProvisioningConnection`
            // throws a plain one, and `QueryException` and `PDOException` are
            // both subclasses of it.
            report($exception);

            $this->components->error(sprintf(
                'The orphan check could not read the server. Tenant leftovers are read on the [%s] connection, '
                .'because the landlord credential reaches the landlord database alone (decision 0002) and would '
                .'report every tenant as missing. Nothing was checked, and nothing was changed. See the '
                .'application log.',
                ProvisioningConnection::NAME,
            ));

            // Exact class, not `instanceof`. The only message worth reading here
            // is the `ProvisioningConnection` refusal, which is a sentence this
            // framework wrote for an operator and carries no value from
            // anywhere; and that class throws a plain `RuntimeException`. An
            // `instanceof` test would admit every subclass of it — including
            // `PDOException`, whose driver message can carry the host and the
            // account name, and `QueryException`, which carries the statement
            // and its bindings (`AGENTS.md` rules 11 and 12). Anything else goes
            // to the application log through `report()` above and nowhere else.
            if ($exception::class === RuntimeException::class) {
                $this->line($exception->getMessage());
            }

            return self::INCOMPLETE;
        }

        $accounts = null;

        if ($this->option('skip-accounts') !== true) {
            try {
                $accounts = $inventory->accounts($like);
            } catch (QueryException $exception) {
                report($exception);

                $this->components->error(sprintf(
                    'The MySQL accounts could not be read, so an account leftover cannot be told from an account '
                    .'this command is not allowed to see. The provisioning account needs [%s] — two non-secret '
                    .'columns, never a password hash — or pass --skip-accounts to check the databases only and '
                    .'have the account axis reported as not checked. See skeleton/README.md, "The provisioning '
                    .'credential". Nothing was changed.',
                    self::ACCOUNT_GRANT,
                ));

                return self::INCOMPLETE;
            }
        }

        $report = OrphanReport::from(
            $names,
            $rows,
            $schemas,
            $tables,
            $accounts,
            $migrationsTable,
            self::auditEvidence(),
        );

        $this->option('json') === true
            ? $this->printJson($report)
            : $this->printTable($report);

        return $report->isEmpty() ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The tenant rows, as the five plain columns the classifier compares.
     *
     * `db_password` is deliberately not selected: a report-only command has no
     * use for a credential, and a column that is never read cannot be leaked
     * (`AGENTS.md` rule 12). `name` is not selected either (decision 0015).
     *
     * @return list<array{id: int, subdomain: string, database: string, db_username: string, state: string}>
     */
    private static function rows(Tenant $prototype): array
    {
        $rows = [];

        $tenants = $prototype->newQuery()->get(['id', 'subdomain', 'database', 'db_username', 'state']);

        foreach ($tenants as $tenant) {
            $rows[] = [
                'id' => $tenant->id,
                'subdomain' => $tenant->subdomain,
                'database' => $tenant->database,
                'db_username' => $tenant->db_username,
                'state' => $tenant->state->value,
            ];
        }

        return $rows;
    }

    /**
     * Whether a `tenant.creation_failed` entry says this tenant's creation
     * stopped at the activation step.
     *
     * This is the one question MySQL cannot answer: a suspended tenant with
     * nothing missing is either a creation that failed on its last step or a
     * practice suspended on purpose (decision 0008).
     *
     * A missing audit table, an unresolvable key reference and anything else
     * that throws all come out as `unreadable` rather than as an exception: a
     * detector that cannot read one optional piece of evidence still has a
     * report to deliver. Nothing from the entry is printed but the step — the
     * context column is encrypted data (decision 0016) and the rest of it stays
     * where it is.
     *
     * Shared with `ots:tenant-status` (task T12), which composes the same
     * `OrphanReport` and must not answer this question a second way. Internal
     * to core either way (decision 0014 section 3).
     *
     * @return Closure(int): string
     */
    public static function auditEvidence(): Closure
    {
        return static function (int $tenantId): string {
            try {
                $entries = AuditEntry::query()
                    ->where('tenant_id', $tenantId)
                    ->where('action', CreateTenant::AUDIT_ACTION_FAILED)
                    ->get();

                foreach ($entries as $entry) {
                    $context = $entry->context;

                    if (is_array($context)
                        && ($context['step'] ?? null) === TenantCreationStep::Activation->value) {
                        return OrphanReport::EVIDENCE_ACTIVATION;
                    }
                }

                return OrphanReport::EVIDENCE_NONE;
            } catch (Throwable $exception) {
                report($exception);

                return OrphanReport::EVIDENCE_UNREADABLE;
            }
        };
    }

    /**
     * The migration repository table name, resolved exactly the way Laravel's
     * own `MigrationServiceProvider` resolves it, so this command and the
     * migrator cannot disagree about which table proves a tenant was migrated.
     * Never a literal.
     *
     * Shared with `ots:tenant-status` (task T12) for the same reason
     * {@see self::auditEvidence()} is.
     */
    public static function migrationsTableIn(Repository $config): ?string
    {
        $migrations = $config->get('database.migrations');

        $table = is_array($migrations) ? ($migrations['table'] ?? null) : $migrations;

        return is_string($table) && $table !== '' ? $table : null;
    }

    private function printTable(OrphanReport $report): void
    {
        if (! $report->accountsChecked) {
            $this->components->warn(
                'The MySQL accounts were not checked, because --skip-accounts was passed. An account with no '
                .'tenant row, and a tenant row with no account, are neither reported nor ruled out.',
            );
        }

        if ($report->isEmpty()) {
            $this->components->info($report->accountsChecked
                ? 'No tenant leftovers found.'
                : 'No tenant leftovers found in what was checked.');

            return;
        }

        $this->table(
            ['Finding', 'Tenant', 'Subdomain', 'Database', 'Account', 'Detail'],
            $report->tableRows(),
        );

        foreach ($report->counts() as $finding => $count) {
            $this->line(sprintf('%-22s %d', $finding, $count));
        }

        $this->components->warn(
            'Nothing was repaired and nothing was changed. Removing a leftover means dropping a database, which '
            .'no code path in OTS does (decision 0008).',
        );
    }

    private function printJson(OrphanReport $report): void
    {
        $this->output->writeln(json_encode(
            $report->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));
    }
}
