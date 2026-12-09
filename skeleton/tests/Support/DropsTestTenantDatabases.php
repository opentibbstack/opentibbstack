<?php

declare(strict_types=1);

namespace Tests\Support;

use OpenTibbStack\Core\Database\TestTenantDatabaseTeardown;
use Tests\TestCase;
use Throwable;

/**
 * Drops the throwaway tenant databases this test process allocated (Phase 1
 * task T9b).
 *
 * The suite used to leave one empty `ots_t_<id>_testing` database behind for
 * every tenant a test created, because nothing could drop a tenant database.
 * `OpenTibbStack\Core\Database\TestTenantDatabaseTeardown` can, under one
 * narrow bypass purpose, and this is the suite's end of that.
 *
 * Used from two places, which is deliberate:
 *
 *  - {@see CreatesTenantsForReal::cleanUpRealTenants()}, the normal path, so a
 *    test's databases are gone by the end of its own teardown;
 *  - {@see TestCase::tearDown()}, the net, which catches a test that
 *    threw before its `afterEach` body finished and a future test file that
 *    forgets to clean up at all.
 *
 * Best effort, like {@see ForgetsTestRedisKeys}: a test that broke its own
 * database connection on purpose, or a server that refuses the drop, must not
 * have its result replaced by a teardown failure. What could not be dropped is
 * left for `scripts/clean-test-databases.ps1` and reported by
 * `ots:tenant-orphans`.
 */
trait DropsTestTenantDatabases
{
    /**
     * Drop every database {@see TestTenantDatabases} holds.
     *
     * A name is forgotten when its drop succeeds. A name whose drop failed
     * stays, so the next test's teardown tries again: the usual reason for a
     * failure is the connection the test under way had just broken on purpose
     * (see `tests/Feature/MigrationLockRedisDownTest.php` for the Redis
     * equivalent), and the next test runs on a fresh one.
     *
     * After {@see TestTenantDatabases::MAX_DROP_ATTEMPTS} failures the name is
     * given up on, loudly: a line on STDERR naming the database and the
     * driver's reason, and an entry on {@see TestTenantDatabases::abandoned()}.
     * It is never thrown, because a teardown that failed would replace the
     * result of the test whose teardown it is.
     */
    protected function dropTestTenantDatabases(): void
    {
        foreach (TestTenantDatabases::names() as $database) {
            try {
                app(TestTenantDatabaseTeardown::class)->dropTestTenantDatabase($database);

                TestTenantDatabases::forget($database);
            } catch (Throwable $failure) {
                $attempts = TestTenantDatabases::recordFailedAttempt($database);

                if ($attempts >= TestTenantDatabases::MAX_DROP_ATTEMPTS) {
                    TestTenantDatabases::abandon($database, $attempts, $failure->getMessage());
                }
            }
        }
    }
}
