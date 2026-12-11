<?php

declare(strict_types=1);

namespace Tests\Support;

use OpenTibbStack\Core\Database\TenantDatabaseProvisioner;
use Tests\TestCase;
use Throwable;

/**
 * Drops the throwaway tenant MySQL accounts this test process allocated (Phase
 * 1 task T12).
 *
 * The account half of {@see DropsTestTenantDatabases}, and the same shape. The
 * suite used to leave a `ots_t_<id>_testing` account behind whenever a test
 * deleted the tenant row that named it, or created an account with no row at all
 * ({@see CreatesTenantsForReal::occupyAccount()}), because the drop set was read
 * from the surviving rows. {@see TestTenantAccounts} is the registry that closes
 * that, and this is the suite's end of it.
 *
 * Used from the same two places, for the same reasons:
 *
 *  - {@see CreatesTenantsForReal::cleanUpRealTenants()}, the normal path;
 *  - {@see TestCase::tearDown()}, the net under a test that threw before its
 *    `afterEach` body finished.
 *
 * ## What it refuses
 *
 * It drops through `TenantDatabaseProvisioner::dropAccount()`, which is the
 * production rollback path: `DROP USER IF EXISTS` on the provisioning
 * connection, with the account host coming from configuration rather than from a
 * literal in a test. **No new statement-policy bypass is involved and none is
 * needed** — unlike `DROP DATABASE`, `DROP USER` is already permitted on a
 * guarded connection.
 *
 * Two walls before that statement is reached: the environment must be exactly
 * `testing`, and the name must match {@see TestTenantAccounts::NAME_PATTERN}
 * again here even though the registry checked it when it was remembered. A
 * production tenant account, named `ots_t_<id>` with no `_testing` suffix, fails
 * both.
 *
 * Best effort, like the database drop: a test that broke its own connection on
 * purpose, or a server that refuses the drop, must not have its result replaced
 * by a teardown failure. After {@see TestTenantAccounts::MAX_DROP_ATTEMPTS}
 * failures the name is given up on, loudly. What could not be dropped is left
 * for `scripts/clean-test-databases.ps1` and reported by `ots:tenant-orphans` as
 * `account_without_row`.
 */
trait DropsTestTenantAccounts
{
    /**
     * Drop every account {@see TestTenantAccounts} holds.
     */
    protected function dropTestTenantAccounts(): void
    {
        if (app()->environment() !== 'testing') {
            // Not a throw: this runs in teardown, and the environment guard is
            // about never dropping an account anywhere else, not about failing
            // the test that happened to be running.
            return;
        }

        foreach (TestTenantAccounts::names() as $account) {
            if (preg_match(TestTenantAccounts::NAME_PATTERN, $account) !== 1) {
                // Unreachable through the registry, which checks the same
                // pattern when a name is remembered. Kept as the second wall,
                // in the shape TestTenantDatabaseTeardown uses: neither wall
                // trusts the other.
                TestTenantAccounts::forget($account);

                continue;
            }

            try {
                app(TenantDatabaseProvisioner::class)->dropAccount($account);

                TestTenantAccounts::forget($account);
            } catch (Throwable $failure) {
                $attempts = TestTenantAccounts::recordFailedAttempt($account);

                if ($attempts >= TestTenantAccounts::MAX_DROP_ATTEMPTS) {
                    TestTenantAccounts::abandon($account, $attempts, $failure->getMessage());
                }
            }
        }
    }
}
