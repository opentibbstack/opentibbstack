<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * The names of the throwaway tenant MySQL accounts this test process allocated
 * (Phase 1 task T12).
 *
 * ## Why this exists beside {@see TestTenantDatabases}
 *
 * `CreatesTenantsForReal::cleanUpRealTenants()` derives the accounts to drop
 * from the `tenants` rows that survived the test. That covers the ordinary
 * case and misses two:
 *
 *  - a test that **deletes the row** whose account exists, which is how an
 *    orphan is made on purpose (`tests/Feature/TenantOrphansRealTest.php`);
 *  - an account created with **no row at all**, through
 *    {@see CreatesTenantsForReal::occupyAccount()}, to make the `CREATE USER`
 *    step of a creation collide for real.
 *
 * Either leaves a `ots_t_<id>_testing` MySQL account on the server after a
 * green run. Databases do not leak the same way, because
 * `TestTenantDatabases` is a registry of allocated names rather than a read of
 * rows; this is that same registry for accounts, and this file is the reason the
 * two are symmetrical.
 *
 * ## The same safety, deliberately
 *
 *  - **Only names this process registered.** Nothing sweeps the server by
 *    pattern: a `ots_t_%_testing` sweep would drop a concurrent run's live
 *    tenant accounts while its tests were still authenticating as them. An
 *    older run's leftovers are `scripts/clean-test-databases.ps1`'s job and are
 *    reported by `ots:tenant-orphans` as `account_without_row`.
 *  - **The name pattern is checked here and again at the drop**
 *    ({@see DropsTestTenantAccounts}), so a name that could never be dropped
 *    cannot sit in this list, and a name that reached the dropper by any other
 *    route is refused there.
 *  - **The environment must be `testing`**, checked by the dropper before it
 *    looks at a name.
 *  - **A three-attempt cap**, and giving up is never silent and never fatal.
 *
 * A static holder rather than instance state on a trait, for the reason
 * {@see TestTenantDatabases} gives: the drain runs from
 * `Tests\TestCase::tearDown()` for a test that threw before its own `afterEach`
 * finished, and that has to see names registered by whatever object the test was
 * using.
 */
final class TestTenantAccounts
{
    /**
     * What a name has to look like before it is even remembered: the same shape
     * a throwaway tenant database has, because `TenantNames` derives a tenant's
     * account name and its database name from the same id and the same prefix.
     */
    public const string NAME_PATTERN = '/\Aots_t_\d{1,40}_testing\z/D';

    /**
     * How many times one account may fail to drop before the suite stops trying
     * it. The same cap, for the same reasons, as the database registry.
     */
    public const int MAX_DROP_ATTEMPTS = 3;

    /**
     * The names to drop, mapped to how many drops of each have failed so far.
     *
     * @var array<string, int>
     */
    private static array $names = [];

    /**
     * The names given up on, in the order they were abandoned.
     *
     * @var list<string>
     */
    private static array $abandoned = [];

    private function __construct() {}

    /**
     * Remember an account name this process allocated or created.
     *
     * @throws RuntimeException When the name is not a throwaway tenant account
     *                          name. A test that asks for anything else to be
     *                          dropped has a bug, and finding out at teardown
     *                          would be finding out too late.
     */
    public static function remember(string $account): void
    {
        if (preg_match(self::NAME_PATTERN, $account) !== 1) {
            throw new RuntimeException(sprintf(
                'Refusing to track [%s] for teardown: it is not a throwaway tenant account name of the form '
                .'ots_t_<digits>_testing.',
                $account,
            ));
        }

        self::$names[$account] ??= 0;
    }

    /**
     * The names allocated and not yet dropped.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(self::$names);
    }

    public static function forget(string $account): void
    {
        unset(self::$names[$account]);
    }

    /**
     * Record one failed drop, and report how many have failed for this name.
     *
     * The name stays in the list, so the next test's teardown tries again.
     */
    public static function recordFailedAttempt(string $account): int
    {
        if (! array_key_exists($account, self::$names)) {
            return 0;
        }

        return ++self::$names[$account];
    }

    /**
     * Stop trying to drop one name, and say so.
     *
     * Never thrown, for the reason the database registry gives: a teardown that
     * failed the test whose teardown it is would replace that test's own result.
     * The line goes through {@see TestTenantDatabases::abandon()}'s destination
     * rules — STDERR by default, swappable by the one test that drives the cap —
     * and the name goes on {@see self::abandoned()} for a test to assert on.
     */
    public static function abandon(string $account, int $attempts, string $reason): void
    {
        self::forget($account);
        self::$abandoned[] = $account;

        TestTenantDatabases::write(sprintf(
            "\nOTS test teardown: giving up on dropping MySQL account [%s] after %d failed attempts. MySQL or "
            ."the connection said: %s. Drop it by hand — see scripts/clean-test-databases.ps1.\n",
            $account,
            $attempts,
            $reason,
        ));
    }

    /**
     * The names given up on in this process.
     *
     * @return list<string>
     */
    public static function abandoned(): array
    {
        return self::$abandoned;
    }

    /**
     * Forget everything, for a test that needs to assert on an empty registry.
     *
     * Dropping nothing: this only clears the bookkeeping. A test that calls it
     * owns whatever it has created.
     */
    public static function reset(): void
    {
        self::$names = [];
        self::$abandoned = [];
    }
}
