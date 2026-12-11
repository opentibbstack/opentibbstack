<?php

declare(strict_types=1);

namespace Tests\Isolation;

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use OpenTibbStack\Core\Tenancy\TenantNames;
use RuntimeException;
use Tests\Isolation\Cases\CacheIsolationCase;
use Tests\Isolation\Cases\QueueIsolationCase;
use Tests\Isolation\Cases\SessionIsolationCase;
use Tests\Isolation\Cases\TenantRowsIsolationCase;
use Tests\Support\CreatesTenantsForReal;
use Tests\Support\TestTenantAccounts;
use Tests\Support\TestTenantDatabases;
use Throwable;

/**
 * Builds N real tenants for an isolation test (Phase 1 deliverable 9, task T7).
 *
 * Real means real: each tenant comes out of
 * {@see OpenTibbStack\Core\Tenancy\CreateTenant}, the same action the creation
 * command and the Phase 5 platform-admin screen use, so every tenant has its
 * own database, its own MySQL account, that account's grants on that one
 * database and the tenant schema inside it. Nothing here hand-writes a `GRANT`
 * or a `CREATE USER`: a harness that provisioned its own accounts would prove
 * its own SQL rather than the framework's.
 *
 * This trait composes {@see CreatesTenantsForReal} (task T6) rather than
 * repeating it, so the guards, the cleanup and the cross-tenant login probe are
 * the ones already proved by the creation tests.
 *
 * ## The two ids are decimal prefixes of one another
 *
 * The ids are not consecutive and not random: they are `N`, `N * 10`,
 * `N * 100`, so each tenant's database name is a prefix of the next one's —
 * `ots_t_1234567_testing` and `ots_t_12345670_testing`. The database argument of
 * `GRANT` is a LIKE pattern, so a grant that is one wildcard too wide, for
 * example `ots\_t\_1234567%`, would cover the second tenant's database as well.
 * Two unrelated ids would not notice that; these do.
 *
 * ## Cost
 *
 * One tenant costs a `CREATE DATABASE`, a `CREATE USER`, one `GRANT`, a run of
 * the tenant migrator (the migration folder is still empty — task T3a shipped
 * the command that runs it, not a migration, and the first tenant migration
 * lands in Phase 2 — so that is the migrations table alone) and whatever the
 * isolation cases create. The
 * matrix therefore builds one set of tenants per run and loops every case
 * against it, rather than one set per case: the cost is in the tenants, not in
 * the cases.
 *
 * ## What it leaves behind
 *
 * The same as every other real-tenant test: nothing, once teardown has run.
 * Tables, MySQL accounts and the databases themselves are all dropped (task
 * T9b); the databases go through the one narrow purpose that permits
 * `DROP DATABASE` for a `ots_t_<digits>_testing` name in the testing
 * environment. No code path outside the test harness deletes a tenant database
 * (decision 0008). A run killed before its teardown still leaves one behind:
 * `skeleton/README.md` carries the SQL to list and drop those, and
 * `ots:tenant-orphans` (task T6a) reports them as `database_without_row`.
 */
trait CreatesIsolatedTenants
{
    use CreatesTenantsForReal;

    /**
     * The tenants built for this test, in the order they were created.
     *
     * @var list<Tenant>
     */
    protected array $isolationTenants = [];

    /**
     * The id of the first tenant. Every later one is this times a power of ten.
     */
    protected int $isolationBaseId = 0;

    /**
     * Build $count real tenants and leave no tenant current.
     *
     * Called explicitly from a `beforeEach`, not through a `setUp` hook, so it
     * cannot run before the landlord schema that
     * {@see Tests\Support\RefreshesLandlordDatabase} rebuilds.
     *
     * @return list<Tenant>
     */
    protected function createIsolatedTenants(int $count = 2): array
    {
        if ($count < 2) {
            throw new RuntimeException(
                "Refusing to build {$count} tenants: an isolation matrix needs at least two sides.",
            );
        }

        $this->prepareRealTenantCreation();

        // Seven digits, so the last tenant's id still fits a MySQL account name
        // with the prefix, the suffix and the zeros appended below. Checked
        // rather than assumed, two lines down.
        $this->isolationBaseId = random_int(1_000_000, 9_999_999);
        $this->isolationTenants = [];

        $names = app(TenantNames::class);

        for ($index = 0; $index < $count; $index++) {
            $id = $this->isolationBaseId * 10 ** $index;

            $account = $names->account($id);

            if (strlen($account) > TenantNames::MAX_ACCOUNT_LENGTH) {
                throw new RuntimeException(sprintf(
                    'Refusing to build %d tenants: the last account name [%s] is %d characters, over the %d MySQL '
                    .'allows. Lower the tenant count.',
                    $count,
                    $account,
                    strlen($account),
                    TenantNames::MAX_ACCOUNT_LENGTH,
                ));
            }

            $this->pointNextTenantIdAt($id);

            $this->isolationTenants[] = app(CreateTenant::class)->create(
                IsolationProbe::practiceName($index + 1),
                IsolationProbe::subdomain($index + 1),
            );
        }

        Tenant::forgetCurrent();

        return $this->isolationTenants;
    }

    /**
     * Drop every table and every MySQL account the tenants of this test used,
     * and leave no tenant current.
     */
    protected function cleanUpIsolatedTenants(): void
    {
        $this->forgetIsolationRedisKeys();

        Tenant::forgetCurrent();

        $this->cleanUpRealTenants();

        $this->isolationTenants = [];
    }

    /**
     * Remove the cache entry and the session this test wrote for each tenant.
     *
     * By name, with the tenant current so the framework composes the same keys it
     * wrote under, and never with a pattern: the suite does not run `FLUSHDB`,
     * does not run `FLUSHALL` and does not delete a key it did not create (task
     * T8). Both also carry a TTL, so a run that dies before this still leaves
     * nothing for long.
     *
     * Best effort. A Redis that has gone away between the test and its cleanup
     * is a failure the test itself reports; a throw from here would replace that
     * failure with a less useful one.
     */
    private function forgetIsolationRedisKeys(): void
    {
        $cache = new CacheIsolationCase;
        $session = new SessionIsolationCase;
        $queue = new QueueIsolationCase;

        foreach ($this->isolationTenants as $tenant) {
            try {
                $tenant->makeCurrent();

                $cache->forget();
                $session->forget();
                $queue->forget();
            } catch (Throwable) {
                // Reported by the test, not here.
            }
        }

        Tenant::forgetCurrent();
    }

    /**
     * The marker that stands for one tenant in every surface.
     */
    protected function markerFor(Tenant $tenant): string
    {
        return IsolationProbe::marker($tenant);
    }

    /**
     * Every marker in this test, in tenant order.
     *
     * @return list<string>
     */
    protected function isolationMarkers(): array
    {
        return array_map(
            fn (Tenant $tenant): string => $this->markerFor($tenant),
            $this->isolationTenants,
        );
    }

    /**
     * Give every tenant of this test the probe table and its own marker row.
     *
     * Runs the same {@see TenantRowsIsolationCase} the matrix runs, so a test
     * that wants a readable row per tenant gets exactly what the isolation case
     * writes rather than a second, nearly identical fixture.
     */
    protected function seedProbeMarkers(): void
    {
        $case = new TenantRowsIsolationCase;

        foreach ($this->isolationTenants as $tenant) {
            $tenant->makeCurrent();

            $case->prepare($tenant);
            $case->write($tenant, $this->markerFor($tenant));
        }

        Tenant::forgetCurrent();
    }

    /**
     * The markers the current tenant can see in the probe table.
     *
     * Deliberately one query on the tenant connection with no database named
     * anywhere: if the connection has not moved, this reads the wrong tenant's
     * row, which is what every test using it is about.
     *
     * @return list<string>
     */
    protected function probeMarkers(): array
    {
        return (new TenantRowsIsolationCase)->readAll(Tenant::current() ?? new Tenant);
    }

    /**
     * The database the tenant connection is actually attached to right now.
     */
    protected function liveTenantDatabase(): string
    {
        return (string) DB::connection(TenantConnection::NAME)->getDatabaseName();
    }

    /**
     * The MySQL account the tenant connection is actually authenticated as.
     */
    protected function liveTenantUser(): string
    {
        $user = DB::connection(TenantConnection::NAME)->selectOne('select current_user() as who');

        $who = is_object($user) ? ($user->who ?? '') : '';

        // MySQL reports current_user() as account@host. The account is what
        // identifies the tenant's own user.
        return explode('@', (string) $who)[0];
    }

    /**
     * Make the next created tenant get exactly this id.
     *
     * One `ALTER` per tenant, so the ids are the chosen powers of ten rather
     * than whatever the table had reached. InnoDB ignores an auto-increment
     * lower than the table's current maximum, which is why the ids only ever
     * rise. `tenants` is not a protected table, so this needs no statement
     * policy bypass.
     */
    private function pointNextTenantIdAt(int $id): void
    {
        $this->nextTenantId = $id;

        // Remembered before the tenant exists, for the reason given in
        // Tests\Support\CreatesTenantsForReal::prepareRealTenantCreation():
        // a half-made tenant still leaves a database behind, and teardown drops
        // only the names this process allocated.
        TestTenantDatabases::remember($this->expectedDatabase($id));

        // The account too (task T12), for the reason
        // Tests\Support\TestTenantAccounts gives: an account whose row a test
        // deletes is invisible to the row-derived drop.
        TestTenantAccounts::remember($this->expectedAccount($id));

        DB::connection(LandlordMigrations::CONNECTION)
            ->statement('ALTER TABLE tenants AUTO_INCREMENT = '.$id);
    }
}
