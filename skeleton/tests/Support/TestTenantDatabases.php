<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use RuntimeException;
use Tests\Isolation\CreatesIsolatedTenants;

/**
 * The names of the throwaway tenant databases this test process allocated
 * (Phase 1 task T9b).
 *
 * ## Why a registry, and not "every database matching the pattern"
 *
 * A sweep of every `ots_t_%_testing` schema on the server would also clean up
 * leftovers from older runs, and would drop a *concurrent* run's live tenant
 * databases while its tests were still using them. Overlapping runs have
 * happened. So the suite drops only what this process allocated, held here, in
 * memory, for the life of the process. Cleaning up after an older run is what
 * `scripts/clean-test-databases.ps1` is for, which a human starts.
 *
 * ## What "allocated" means, and the residual risk
 *
 * Three things put a name in here, and the first is the one that makes the list
 * complete:
 *
 *  - {@see TracksCreatedTestTenantDatabases}, a listener on the statements this
 *    process executes, which records a name when a plain `CREATE DATABASE`
 *    succeeds. That is true however the id was chosen — including the id
 *    AUTO_INCREMENT hands a second tenant created in one test, which nothing
 *    allocates;
 *
 *  - an id this process pushed the `tenants` auto-increment to, through
 *    {@see CreatesTenantsForReal::prepareRealTenantCreation()} or
 *    {@see CreatesIsolatedTenants::createIsolatedTenants()}.
 *    The name is registered when the id is chosen, before the tenant exists,
 *    because a creation that fails half way through still leaves a database
 *    behind — that is the leak being closed;
 *  - a database a test created directly, through
 *    {@see CreatesTenantsForReal::occupyDatabase()}, registered once the
 *    `CREATE DATABASE` has returned.
 *
 * Registering a name before the database exists is why the drop uses
 * `DROP DATABASE IF EXISTS`: an allocated name that was never created is a
 * no-op.
 *
 * The honest residual risk is a concurrent run that happened to allocate the
 * same id. Ids come from `random_int(1_000_000, 999_999_999)` for a single
 * tenant, and from a `random_int(1_000_000, 9_999_999)` base times a power of
 * ten for the isolation harness, so for two runs overlapping in time the chance
 * of a shared id is small but not zero — the isolation base is the narrower of
 * the two ranges and therefore the weaker one. It is not nil and is not claimed
 * to be: two concurrent runs already destroy each other's work, because they
 * share the landlord test database named in `skeleton/phpunit.xml` and
 * {@see RefreshesLandlordDatabase} drops every table in it at every setUp. Run
 * the suite once at a time.
 *
 * A static holder rather than instance state on a trait, because the drain runs
 * from `Tests\TestCase::tearDown()` for a test that threw before its own
 * `afterEach` finished, and that has to see names registered by whatever object
 * the test was using.
 */
final class TestTenantDatabases
{
    /**
     * What a name has to look like before it is even remembered: the same shape
     * `OpenTibbStack\Core\Database\TestTenantDatabaseTeardown` will drop, so a
     * name that could never be dropped cannot silently sit in this list.
     */
    public const string NAME_PATTERN = '/\Aots_t_\d{1,40}_testing\z/D';

    /**
     * How many times one database may fail to drop before the suite stops
     * trying it.
     *
     * A drop runs at the end of every test, so a name that cannot be dropped
     * would otherwise be attempted hundreds of times in one run, each attempt
     * reaching MySQL and each failure swallowed. Three attempts is enough to
     * ride out a connection that was broken on purpose by the test that held
     * it, and few enough to stay cheap.
     */
    public const int MAX_DROP_ATTEMPTS = 3;

    /**
     * The names to drop, mapped to how many drops of each have failed so far.
     * Keys, so registering one twice is one entry.
     *
     * @var array<string, int>
     */
    private static array $names = [];

    /**
     * The names given up on, in the order they were abandoned.
     *
     * Kept so that giving up is never silent: {@see self::abandon()} also
     * writes a line to STDERR, and a test can assert on this list rather than
     * on the output.
     *
     * @var list<string>
     */
    private static array $abandoned = [];

    /**
     * Where {@see self::abandon()} writes, when a test has asked to capture it.
     *
     * Null is the real behaviour and the default: a line on STDERR, which is
     * what makes a genuine give-up visible in a run and in CI logs. The one
     * test that drives the retry cap on purpose (`TestTenantDatabaseTeardownTest`)
     * swaps a closure in and asserts on what it captured, so a green run prints
     * nothing — the message is still produced, still asserted, and still goes to
     * STDERR for every caller that has not swapped it.
     *
     * Reset in `Tests\TestCase::tearDown()`, so a test that swaps it cannot
     * silence the next test's teardown.
     *
     * @var (Closure(string): void)|null
     */
    private static ?Closure $writer = null;

    private function __construct() {}

    /**
     * Capture the give-up line instead of writing it to STDERR.
     *
     * @param  Closure(string): void  $writer
     */
    public static function writeWith(Closure $writer): void
    {
        self::$writer = $writer;
    }

    /**
     * Put the give-up line back on STDERR.
     */
    public static function resetWriter(): void
    {
        self::$writer = null;
    }

    /**
     * Remember a name this process allocated or created.
     *
     * @throws RuntimeException When the name is not a throwaway tenant database
     *                          name. A test that asks for anything else to be
     *                          dropped has a bug, and finding out at teardown
     *                          would be finding out too late.
     */
    public static function remember(string $database): void
    {
        if (preg_match(self::NAME_PATTERN, $database) !== 1) {
            throw new RuntimeException(sprintf(
                'Refusing to track [%s] for teardown: it is not a throwaway tenant database name of the form '
                .'ots_t_<digits>_testing.',
                $database,
            ));
        }

        self::$names[$database] ??= 0;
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

    public static function forget(string $database): void
    {
        unset(self::$names[$database]);
    }

    /**
     * Record one failed drop, and report how many have failed for this name.
     *
     * The name stays in the list, so the next test's teardown tries again: a
     * failure is usually the connection the test under way had just broken, and
     * the next test has a fresh one.
     */
    public static function recordFailedAttempt(string $database): int
    {
        if (! array_key_exists($database, self::$names)) {
            return 0;
        }

        return ++self::$names[$database];
    }

    /**
     * Stop trying to drop one name, and say so.
     *
     * Not silent, and not fatal either: a teardown that failed the test whose
     * teardown it is would replace that test's own result, which is the one
     * thing cleanup must never do (AGENTS.md rule 28 in spirit — a test reports
     * what it tested). So the line goes to STDERR, where it appears in the run
     * output and in CI logs, and the name goes on {@see self::abandoned()} for a
     * test to assert on.
     *
     * The destination is swappable ({@see self::writeWith()}) so the test that
     * drives the retry cap on purpose does not print a give-up line in every
     * green run. Nothing else swaps it, and the default is STDERR.
     */
    public static function abandon(string $database, int $attempts, string $reason): void
    {
        self::forget($database);
        self::$abandoned[] = $database;

        $line = sprintf(
            "\nOTS test teardown: giving up on dropping database [%s] after %d failed attempts. MySQL or the "
            ."connection said: %s. Drop it by hand — see scripts/clean-test-databases.ps1.\n",
            $database,
            $attempts,
            $reason,
        );

        self::write($line);
    }

    /**
     * Write one teardown line where give-up lines go: STDERR, unless a test has
     * swapped the destination.
     *
     * Public because {@see TestTenantAccounts} gives up on an account the same
     * way this gives up on a database, and both must obey one destination rule —
     * otherwise swapping the writer in a test would silence one and not the
     * other.
     */
    public static function write(string $line): void
    {
        $writer = self::$writer;

        if ($writer === null) {
            fwrite(STDERR, $line);

            return;
        }

        $writer($line);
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
