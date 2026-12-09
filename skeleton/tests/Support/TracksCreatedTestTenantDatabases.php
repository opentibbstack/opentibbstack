<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Records every throwaway tenant database this test process actually creates
 * (Phase 1 task T9b).
 *
 * ## Why the statement, and not the id
 *
 * {@see CreatesTenantsForReal::prepareRealTenantCreation()} pushes the `tenants`
 * auto-increment to one id per test and registers the name that id will
 * produce. That covers the first tenant of a test and misses every later one: a
 * second `CreateTenant::create()` in the same test takes its id from
 * AUTO_INCREMENT — the previous id plus one — so nothing allocated it, and its
 * database used to survive teardown. `tests/Feature/CreateTenantTest.php`
 * creates two tenants in one test and leaked exactly one database per run
 * because of it.
 *
 * So the record is the statement that created the database, which is true
 * however the id was chosen.
 *
 * ## Why this cannot reach another run's database
 *
 * `DB::listen` is handed `QueryExecuted` events for statements **this process
 * executed**, after they succeeded. It is not a scan of the server and not a
 * read of the `tenants` table: a database another run created raises no event
 * here. That keeps the rule the teardown lives by — never drop a database this
 * process did not create or allocate — intact, and makes it tighter than the
 * allocation record alone.
 *
 * ## Only a plain CREATE DATABASE
 *
 * `CREATE DATABASE IF NOT EXISTS` is deliberately **not** matched. It succeeds
 * whether or not it created anything, so it is not evidence of creation: the
 * database may be one an earlier run left, or one another process is using.
 * {@see CreatesTenantsForReal::occupyDatabase()} is the one place that issues
 * it, and it registers its name itself, because there the test knows it is
 * working on its own throwaway name.
 *
 * The provisioner's own statement is a plain `CREATE DATABASE` with no
 * `IF NOT EXISTS`, on purpose — see
 * `OpenTibbStack\Core\Database\TenantDatabaseProvisioner`, "Not idempotent, on
 * purpose" — so every database a tenant creation makes is matched here.
 */
trait TracksCreatedTestTenantDatabases
{
    /**
     * A plain `CREATE DATABASE` of a throwaway tenant database name.
     *
     * Anchored at the start with `\A`, and `IF NOT EXISTS` is absent from the
     * pattern rather than optional in it, so an idempotent create does not
     * match. The identifier is backtick-quoted because that is how both the
     * provisioner and the harness write it; an unquoted name would not match,
     * and no code in OTS writes one.
     */
    private const string CREATE_DATABASE_PATTERN = '~\ACREATE DATABASE `(ots_t_\d{1,40}_testing)`~';

    /**
     * Listen for the rest of this test's statements.
     *
     * Registered per application instance, from {@see TestCase::setUp()},
     * so it is in place before a test body runs and goes away with the
     * application the test used.
     */
    protected function trackCreatedTestTenantDatabases(): void
    {
        DB::listen(static function (QueryExecuted $query): void {
            if (preg_match(self::CREATE_DATABASE_PATTERN, $query->sql, $matches) === 1) {
                TestTenantDatabases::remember($matches[1]);
            }
        });
    }
}
