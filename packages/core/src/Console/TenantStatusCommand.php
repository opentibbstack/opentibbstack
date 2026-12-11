<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Database\ProvisioningConnection;
use OpenTibbStack\Core\Database\TenantObjectInventory;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\OrphanReport;
use OpenTibbStack\Core\Tenancy\TenantMigrations;
use OpenTibbStack\Core\Tenancy\TenantNames;
use OpenTibbStack\Core\Tenancy\TenantSelection;
use OpenTibbStack\Core\Tenancy\TenantStatusReport;
use RuntimeException;
use Spatie\Multitenancy\Contracts\IsTenant;
use Throwable;

/**
 * One line per tenant: its state, whether its schema is current, and whether
 * anything of its is orphaned (Phase 1 task T12).
 *
 * The MASTERPLAN open item behind this says there is "no per-tenant migration
 * status or rollback command" and that "which tenants are behind" is "a report
 * of the same shape as the T6a orphan detector". This is the status half. The
 * rollback half is deliberately not a command — `skeleton/README.md`, "Undoing a
 * Phase 1 change", says what an operator can and cannot undo, and the MASTERPLAN
 * row hands a per-tenant rollback command to the phase that ships the first
 * tenant migration.
 *
 * ## It repairs nothing and writes nothing
 *
 * No `CREATE`, no `DROP`, no `GRANT`, no `ALTER`; no write to the `tenants`
 * table, no state change, no migration run, no tenant left current. Reads only:
 * the `tenants` table, three `SELECT`s against the MySQL catalogue
 * (`TenantObjectInventory`), one read of the central audit log for one finding,
 * and — unless `--skip-schema` — each tenant's own migration repository, as that
 * tenant's own MySQL account.
 *
 * **No audit entry is written,** for the reason `TenantOrphansCommand` gives in
 * full: `AGENTS.md` rule 18 lists the actions that are audited and rule 19 adds
 * reads of patient data; this does none of them, changes nothing and reads no
 * tenant data. `ots:migrate-landlord-status` and `ots:tenant-orphans`, the other
 * two read-only commands, write none either.
 *
 * **No migration lock is taken.** The lock exists to stop two writers being
 * inside one tenant database at once (task T8); this is not a writer, and a
 * report an operator cannot get while a long migration run holds the lock is a
 * report missing at the moment it is most wanted.
 *
 * ## What it prints, and what it will not print
 *
 * A tenant by `id` and `subdomain`, its state, its schema word and the keys of
 * whatever the orphan detector found for it. **Never the practice name**
 * (decision 0015), never the database name, never the MySQL account, never
 * anything from `db_password` — which is not selected by the list query at all —
 * and never a driver message, which carries the statement and its bindings.
 * Failures go to the application log through `report()`.
 *
 * With `--tenant`, the exit code answers for the named tenants: a leftover with
 * no tenant row is still printed in the footer but does not make a one-tenant
 * check fail, because a runbook step that asked about one practice cannot be
 * failed by another practice's orphan. A whole-platform run is the one that
 * fails on those.
 *
 * That is narrower than `ots:tenant-orphans`, which prints a database and an
 * account because for a leftover with no tenant row the name *is* the object.
 * Every row here has a tenant behind it, so the id and the subdomain are enough,
 * and leftovers with no row are **counted** in a footer line that points at
 * `ots:tenant-orphans` for the names.
 *
 * ## Two queries per tenant, and why
 *
 * The list query selects five plain columns and never `name` or `db_password`.
 * The schema axis then loads each selected tenant's full row inside the loop,
 * the way `TenantIteration` does, for one reason only: making a tenant current
 * needs its `db_username` and its `db_password` through the
 * `TenantDatabasePassword` cast, and nothing can connect to a tenant database
 * without them. Nothing from that row is printed, logged or put in a message.
 *
 * ## It runs on the provisioning credential
 *
 * For the reason `TenantObjectInventory` gives: `information_schema.schemata`
 * lists only the schemas the connected account has a privilege on, and in
 * production the landlord credential reaches the landlord database alone
 * (decision 0002), so every tenant would look like a leftover. The account axis
 * needs one grant beyond that, `SELECT (User, Host) ON mysql.user`; without it
 * the run exits 2 and names `--skip-accounts` rather than reporting a clean
 * account axis.
 *
 * ## Connect timeouts
 *
 * OTS configures none for tenant connections, so the driver default applies. A
 * refused or denied connection fails immediately; only a host that never answers
 * waits. `skeleton/README.md` carries the worst case and the two options for a
 * platform with many tenants on remote hosts, and a MASTERPLAN open item hands
 * the decision on a bounded timeout to Max.
 */
final class TenantStatusCommand extends Command
{
    /**
     * The check could not be completed, so neither 0 nor 1 would be true. The
     * same meaning and the same number `ots:tenant-orphans` uses.
     */
    public const int INCOMPLETE = 2;

    protected $signature = 'ots:tenant-status
        {--tenant=* : One tenant, by id or subdomain. Repeatable. Narrows what is printed, never what is checked}
        {--json : Print one JSON document instead of the table}
        {--skip-accounts : Do not read the MySQL accounts; the account axis is reported as not checked}
        {--skip-schema : Do not connect to any tenant database; the schema column is reported as not checked}';

    protected $description = 'Report each tenant\'s state, whether its schema is current, and what is orphaned. Repairs nothing';

    public function handle(
        TenantNames $names,
        TenantObjectInventory $inventory,
        Repository $config,
        IsTenant $prototype,
        TenantSelection $selection,
        TenantMigrations $migrations,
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

        $migrationsTable = TenantOrphansCommand::migrationsTableIn($config);

        if ($migrationsTable === null) {
            $this->components->error(
                'The migration repository table is not configured at [database.migrations], so this command '
                .'cannot tell a migrated tenant database from a half-migrated one. Nothing was checked.',
            );

            return self::INCOMPLETE;
        }

        $selected = $this->selectedTenantIds($prototype, $selection);

        if ($selected === null) {
            // The refusal has been printed.
            return self::INCOMPLETE;
        }

        $like = TenantObjectInventory::likeFor(TenantNames::PREFIX, $names->suffix);

        try {
            $rows = self::rows($prototype);
            $schemas = $inventory->schemas();
            $tables = $inventory->tablesBySchema($like);
        } catch (RuntimeException $exception) {
            // One catch, because the configuration refusal and the driver failure
            // both arrive as a RuntimeException: `ProvisioningConnection` throws a
            // plain one, and `QueryException` and `PDOException` are both
            // subclasses of it.
            report($exception);

            $this->components->error(sprintf(
                'The tenant status could not be read. Tenant objects are read on the [%s] connection, because the '
                .'landlord credential reaches the landlord database alone (decision 0002) and would report every '
                .'tenant as missing. Nothing was checked, and nothing was changed. See the application log.',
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
                    TenantOrphansCommand::ACCOUNT_GRANT,
                ));

                return self::INCOMPLETE;
            }
        }

        $orphans = OrphanReport::from(
            $names,
            $rows,
            $schemas,
            $tables,
            $accounts,
            $migrationsTable,
            TenantOrphansCommand::auditEvidence(),
        );

        $schemaChecked = $this->option('skip-schema') !== true;

        $report = TenantStatusReport::from(
            $rows,
            $selected,
            $schemaChecked ? $this->schemaAxis($prototype, $migrations, $rows, $selected) : [],
            $orphans,
            $schemaChecked,
        );

        $this->option('json') === true
            ? $this->printJson($report)
            : $this->printTable($report);

        return $report->needsAttention() ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Read each selected tenant's own migration repository, as that tenant's own
     * MySQL account.
     *
     * One tenant failing does not stop the rest, for the reason `TenantIteration`
     * and `ots:migrate-tenants` both give: one practice's unreachable database
     * must not hide the state of every other practice. A tenant that cannot be
     * reached is recorded as null — reported as `unreachable` — and the run
     * carries on. Nothing is repaired either way.
     *
     * The tenant row is loaded here, in the loop, rather than carried in the
     * list: connecting as a tenant needs its credentials, and the list query
     * does not select them.
     *
     * @param  list<array{id: int, subdomain: string, database: string, db_username: string, state: string}>  $rows
     * @param  list<int>  $selected
     * @return array<int, array{ran: int, pending: int, repository: bool}|null>
     */
    private function schemaAxis(
        Tenant $prototype,
        TenantMigrations $migrations,
        array $rows,
        array $selected,
    ): array {
        $axis = [];

        try {
            foreach ($rows as $row) {
                $id = $row['id'];

                if ($selected !== [] && ! in_array($id, $selected, true)) {
                    continue;
                }

                $tenant = $prototype->newQuery()->find($id);

                if (! $tenant instanceof Tenant) {
                    // The row was there when the list was read and is gone now.
                    // Not reachable, and not claimed to be anything else.
                    $axis[$id] = null;

                    continue;
                }

                try {
                    $axis[$id] = $migrations->statusFor($tenant);
                } catch (Throwable $exception) {
                    // Reported, never rendered: a QueryException carries the
                    // statement and its bindings (AGENTS.md rules 11 and 12).
                    report($exception);

                    $axis[$id] = null;
                }
            }
        } finally {
            // On top of the forget() inside TenantMigrations. A process that ran
            // this command does not carry on with a tenant attached to it.
            Tenant::forgetCurrent();
        }

        return $axis;
    }

    /**
     * The tenants to print, or null when the selection was refused.
     *
     * `--state` is deliberately not offered. A status report whose default hid
     * suspended and exited tenants would hide exactly the tenants most likely to
     * be behind on schema, so every state is always reported and `--tenant`
     * narrows by name instead.
     *
     * @return list<int>|null
     */
    private function selectedTenantIds(Tenant $prototype, TenantSelection $selection): ?array
    {
        $named = $this->namedTenants();

        if ($named === []) {
            return [];
        }

        $result = $selection->select($prototype, $named, [], 'Nothing was reported.');

        if ($result['refusal'] !== null) {
            $this->components->error($result['refusal']);

            return null;
        }

        return $result['ids'];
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
     * The tenant rows, as the five plain columns the classifiers compare.
     *
     * `db_password` is deliberately not selected: a report has no use for a
     * credential, and a column that is never read cannot be leaked (`AGENTS.md`
     * rule 12). `name` is not selected either (decision 0015). The schema axis
     * loads the full row per tenant, and prints nothing from it.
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

        // Sorted here rather than in SQL, for the reason `TenantSelection` gives
        // for sorting its ids in PHP: the id is the primary key, so this is the
        // same order either way, and the landlord query stays to the builder
        // methods the architecture checks allow.
        usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        return $rows;
    }

    private function printTable(TenantStatusReport $report): void
    {
        if (! $report->schemaChecked) {
            $this->components->warn(
                'No tenant database was read, because --skip-schema was passed. A tenant behind on schema is '
                .'neither reported nor ruled out.',
            );
        }

        if (! $report->accountsChecked) {
            $this->components->warn(
                'The MySQL accounts were not checked, because --skip-accounts was passed. An account with no '
                .'tenant row, and a tenant row with no account, are neither reported nor ruled out.',
            );
        }

        if ($report->rows === []) {
            $this->components->info('No tenant matched, so nothing was reported.');

            return;
        }

        $this->table(
            ['Tenant', 'Subdomain', 'State', 'Schema', 'Leftovers'],
            $report->tableRows(),
        );

        foreach ($report->schemaCounts() as $word => $count) {
            $this->line(sprintf('%-14s %d', $word, $count));
        }

        if ($report->leftoversWithoutRow !== []) {
            $this->components->warn(sprintf(
                '%d leftover(s) on the server have no tenant row at all, so they have no line above: %s. Run '
                .'ots:tenant-orphans to see them by name.'
                .($report->narrowed ? ' This run was narrowed with --tenant, so they do not set its exit code.' : ''),
                $report->leftoverCount(),
                implode(', ', array_map(
                    static fn (string $finding, int $count): string => $finding.' '.$count,
                    array_keys($report->leftoversWithoutRow),
                    array_values($report->leftoversWithoutRow),
                )),
            ));
        }

        if (! $report->needsAttention()) {
            $this->components->info($report->schemaChecked && $report->accountsChecked
                ? 'Every tenant reported is on the current schema, with nothing orphaned.'
                : 'Nothing to report in what was checked.');
        }

        $this->components->warn(
            'Nothing was changed. This command migrates nothing, repairs nothing and drops nothing.',
        );
    }

    private function printJson(TenantStatusReport $report): void
    {
        $this->output->writeln(json_encode(
            $report->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));
    }
}
