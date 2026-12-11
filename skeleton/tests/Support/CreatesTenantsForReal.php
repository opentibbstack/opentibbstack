<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Database\ProvisioningConnection;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use OpenTibbStack\Core\Tenancy\TenantNames;
use RuntimeException;

/**
 * Runs tenant creation against the real MySQL server (Phase 1 task T6).
 *
 * ## Why every test run uses fresh names
 *
 * The provisioner refuses a database that already exists — a database that is
 * already there is either another tenant's data or an orphan — so a second run
 * against the same name would fail for a reason that has nothing to do with the
 * code under test. This harness therefore pushes the `tenants` auto-increment
 * to a fresh random base in every test, so every created tenant gets a database
 * and an account nothing has used before.
 *
 * ## What it cleans up
 *
 * Everything it created: the tables inside each database, every MySQL account,
 * and, from task T9b, the databases themselves. The drop runs through
 * `OpenTibbStack\Core\Database\TestTenantDatabaseTeardown`, which refuses
 * outside the testing environment and refuses any name that is not
 * `ots_t_<digits>_testing`; the names it is given are the ones this process
 * allocated, held by {@see TestTenantDatabases}. Nothing sweeps the server by
 * pattern, so a concurrent run's live databases are not in the drop set.
 *
 * Accounts are dropped twice over from task T12: once from the `tenants` rows
 * that survived the test, and once from {@see TestTenantAccounts}, the registry
 * of account names this process allocated. The registry is what covers an
 * account whose row the test deleted and an account created with no row at all,
 * neither of which the row-derived drop can see.
 *
 * A run killed before its teardown still leaves a database behind.
 * `skeleton/README.md` carries the SQL to list and drop those by hand,
 * `scripts/clean-test-databases.ps1` does it on Windows, and
 * `ots:tenant-orphans` (task T6a) reports them as `database_without_row`.
 *
 * ## What it needs
 *
 * The same two grants `Tests\Support\CreatesTenantDatabases` needs, which
 * `skeleton/README.md` carries: privileges on the `ots_` database pattern with
 * `GRANT OPTION`, and `CREATE USER`. Missing either fails loudly naming the
 * privilege; no test here is ever skipped (AGENTS.md rule 27).
 */
trait CreatesTenantsForReal
{
    use DropsTestTenantAccounts;
    use DropsTestTenantDatabases;

    /**
     * The id the next tenant created in this test will get, and therefore the
     * database and account names it will be given.
     */
    protected int $nextTenantId = 0;

    protected function prepareRealTenantCreation(): void
    {
        $this->guardTestingEnvironment();

        $this->nextTenantId = random_int(1_000_000, 999_999_999);

        // Remembered before the tenant exists, because a creation that fails
        // after CREATE DATABASE still leaves a database behind, and because the
        // row carrying this name may be deleted by the test itself (see
        // tests/Feature/TenantOrphansRealTest.php). The drop is IF EXISTS, so
        // an id that never became a database costs nothing.
        TestTenantDatabases::remember($this->expectedDatabase());

        // The account, for the same reason and from the same id (task T12). The
        // row-derived drop below misses an account whose row the test deleted,
        // and an account created with no row at all.
        TestTenantAccounts::remember($this->expectedAccount());

        // One ALTER per test, so two tests never ask MySQL for the same
        // database name. `tenants` is not a protected table, so this needs no
        // statement policy bypass.
        DB::connection(LandlordMigrations::CONNECTION)
            ->statement('ALTER TABLE tenants AUTO_INCREMENT = '.$this->nextTenantId);
    }

    /**
     * Drop every table, every MySQL account and every database this test
     * created.
     *
     * The databases are dropped last, and from the names this process
     * allocated rather than from the `tenants` rows: a test is free to delete a
     * row whose database still exists, and one does
     * (tests/Feature/TenantOrphansRealTest.php, which deletes the row to make
     * an orphan). See {@see TestTenantDatabases} for why the drop set is never
     * "everything matching the pattern".
     */
    protected function cleanUpRealTenants(): void
    {
        Tenant::forgetCurrent();

        foreach ($this->createdTenantNames() as $names) {
            [$database, $account] = $names;

            foreach ($this->tablesIn($database) as $table) {
                $this->provisioning()->statement("DROP TABLE IF EXISTS `{$database}`.`{$table}`");
            }

            $this->provisioning()->statement("DROP USER IF EXISTS '{$account}'@'%'");
        }

        // The registry drop (task T12) on top of the row-derived one above: it
        // covers an account whose row this test deleted, and one created with no
        // row at all. DROP USER IF EXISTS is idempotent, so an account already
        // dropped above costs one statement and is then forgotten.
        $this->dropTestTenantAccounts();

        $this->dropTestTenantDatabases();
    }

    /**
     * The names of the tenants created in this test, read from the rows
     * themselves so a tenant created through any path is cleaned up.
     *
     * @return list<array{0: string, 1: string}>
     */
    protected function createdTenantNames(): array
    {
        $names = [];

        foreach (Tenant::query()->get(['database', 'db_username']) as $tenant) {
            $database = (string) $tenant->getAttribute('database');
            $account = (string) $tenant->getAttribute('db_username');

            // Only names this harness could have produced, and only throwaway
            // ones. A row seeded by a test with a made-up name is not touched.
            if (str_ends_with($database, '_testing') && str_starts_with($database, TenantNames::PREFIX)) {
                $names[] = [$database, $account];
            }
        }

        return $names;
    }

    /**
     * The database name the next created tenant will get.
     */
    protected function expectedDatabase(?int $id = null): string
    {
        return TenantNames::PREFIX.($id ?? $this->nextTenantId).'_testing';
    }

    /**
     * The account name the next created tenant will get. The same string as the
     * database name.
     */
    protected function expectedAccount(?int $id = null): string
    {
        return $this->expectedDatabase($id);
    }

    /**
     * Whether a database exists on the server.
     */
    protected function databaseExists(string $database): bool
    {
        return $this->provisioning()->select(
            'select schema_name from information_schema.schemata where schema_name = ?',
            [$database],
        ) !== [];
    }

    /**
     * The tables inside one database, in name order.
     *
     * @return list<string>
     */
    protected function tablesIn(string $database): array
    {
        $rows = $this->provisioning()->select(
            'select table_name as name from information_schema.tables where table_schema = ? order by table_name',
            [$database],
        );

        $tables = [];

        foreach ($rows as $row) {
            $tables[] = (string) (is_object($row) ? ($row->name ?? '') : '');
        }

        return $tables;
    }

    /**
     * Whether a MySQL account exists, decided by trying to create it.
     *
     * `mysql.user` is not readable by a development account that holds
     * `CREATE USER` and nothing else on the `mysql` database, so existence is
     * tested by the one statement that is allowed to care: `CREATE USER`
     * without `IF EXISTS` fails when the account is there. The account is
     * removed again when this created it, so the check leaves the server as it
     * found it.
     */
    protected function accountExists(string $account): bool
    {
        try {
            $this->provisioning()->statement("CREATE USER '{$account}'@'%' IDENTIFIED BY 'ots-probe-testing'");
        } catch (QueryException) {
            return true;
        }

        $this->provisioning()->statement("DROP USER IF EXISTS '{$account}'@'%'");

        return false;
    }

    /**
     * Create a database ahead of the command, to make the CREATE DATABASE step
     * collide for real.
     */
    protected function occupyDatabase(string $database): void
    {
        $this->guardThrowawayName($database);

        $this->provisioning()->statement(
            "CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",
        );

        // Created here rather than by the provisioner, so teardown would not
        // know about it otherwise: there may be no tenant row for this name.
        TestTenantDatabases::remember($database);
    }

    /**
     * Create an account ahead of the command, to make the CREATE USER step
     * collide for real.
     */
    protected function occupyAccount(string $account): void
    {
        $this->guardThrowawayName($account);

        $this->provisioning()->statement(
            "CREATE USER IF NOT EXISTS '{$account}'@'%' IDENTIFIED BY 'ots-occupied-testing'",
        );

        // Created here rather than by the provisioner, and there may be no
        // tenant row naming it, so teardown would not know about it otherwise
        // (task T12).
        TestTenantAccounts::remember($account);
    }

    /**
     * The grants one tenant's own account holds, read as that account itself.
     *
     * `SHOW GRANTS` with no `FOR` clause reports the current user's own grants
     * and needs no privilege on the `mysql` database, which is what makes this
     * assertable from a development machine. It runs on the tenant connection,
     * so it is authenticated as the tenant's own MySQL user.
     *
     * @return list<string>
     */
    protected function grantsForCurrentTenant(): array
    {
        $rows = DB::connection(TenantConnection::NAME)->select('SHOW GRANTS');

        $grants = [];

        foreach ($rows as $row) {
            foreach ((array) $row as $value) {
                $grants[] = (string) $value;
            }
        }

        return $grants;
    }

    /**
     * Try to reach one tenant's database with another tenant's credentials.
     *
     * A throwaway connection built in the test rather than through the
     * switch-tenant task, because the point is a pairing the task would never
     * produce: tenant A's user against tenant B's database.
     *
     * @return string The driver's refusal, or an empty string when the query
     *                succeeded, which is an isolation break.
     */
    protected function refusalForCrossTenantLogin(Tenant $credentialsOf, Tenant $databaseOf): string
    {
        $probe = 'ots_cross_tenant_probe';

        config([
            'database.connections.'.$probe => array_replace(
                (array) config('database.connections.'.TenantConnection::NAME),
                [
                    'database' => (string) $databaseOf->getAttribute('database'),
                    'username' => (string) $credentialsOf->getAttribute('db_username'),
                    'password' => (string) $credentialsOf->getAttribute('db_password'),
                ],
            ),
        ]);

        DB::purge($probe);

        try {
            DB::connection($probe)->select('select 1');
        } catch (QueryException $exception) {
            return $exception->getPrevious()?->getMessage() ?? 'refused with no reason from the driver';
        } finally {
            DB::purge($probe);
        }

        return '';
    }

    /**
     * The provisioning connection, prepared the same way the provisioner
     * prepares it.
     */
    protected function provisioning(): Connection
    {
        $name = app(ProvisioningConnection::class)->prepare();

        return DB::connection($name);
    }

    private function guardTestingEnvironment(): void
    {
        $environment = app()->environment();

        if ($environment !== 'testing') {
            throw new RuntimeException(
                "Refusing to create tenants for real: the environment is [{$environment}], not testing.",
            );
        }

        $suffix = config(TenantNames::SUFFIX_CONFIG_KEY);

        if ($suffix !== '_testing') {
            throw new RuntimeException(sprintf(
                'Refusing to create tenants for real: [%s] is not [_testing], so a database this test creates '
                .'would not be recognisable as throwaway and nothing can drop it afterwards.',
                TenantNames::SUFFIX_CONFIG_KEY,
            ));
        }
    }

    private function guardThrowawayName(string $name): void
    {
        if (! str_ends_with($name, '_testing') || ! str_starts_with($name, TenantNames::PREFIX)) {
            throw new RuntimeException(
                "Refusing to touch [{$name}]: it is not a throwaway tenant name created by this suite.",
            );
        }
    }
}
