<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;
use Tests\Support\DropsTestTenantAccounts;
use Tests\Support\DropsTestTenantDatabases;
use Tests\Support\ForgetsTestRedisKeys;
use Tests\Support\TestTenantDatabases;
use Tests\Support\TracksCreatedTestTenantDatabases;

abstract class TestCase extends BaseTestCase
{
    use DropsTestTenantAccounts;
    use DropsTestTenantDatabases;
    use ForgetsTestRedisKeys;
    use TracksCreatedTestTenantDatabases;

    /**
     * Watch for throwaway tenant databases this test creates (Phase 1 task
     * T9b).
     *
     * After `parent::setUp()`, so the application and its database manager
     * exist, and before any test body runs. Every database a test creates is
     * then recorded from the statement that created it, whatever chose its id —
     * which is what the allocation record alone could not do for a second
     * tenant created in one test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->trackCreatedTestTenantDatabases();
    }

    /**
     * Leave the test Redis as the test found it (Phase 1 task T8).
     *
     * The suite runs against a real Redis, and an HTTP test writes a session key
     * whether or not it looks at one, so cleanup belongs here rather than in
     * each file that happens to notice. Before `parent::tearDown()`, which
     * destroys the application this needs in order to read its own prefix.
     *
     * Only keys under the suite's `ots-testing:` prefix are removed, and never
     * with `FLUSHDB`; see ForgetsTestRedisKeys for the guards.
     */
    protected function tearDown(): void
    {
        $this->forgetTestRedisKeys();

        // The net under the real-tenant harness (Phase 1 task T9b). A test that
        // threw before its own afterEach body finished, or a test file that
        // creates a tenant and never cleans up, would otherwise leave an empty
        // ots_t_<id>_testing database behind. Only names this process created
        // or allocated are dropped, and only before parent::tearDown() destroys the
        // application this needs to resolve the teardown service.
        $this->dropTestTenantDatabases();

        // The same net for MySQL accounts (task T12). Before the databases
        // would do as well — the two are independent — and after keeps the
        // order teardown already has: tables, accounts, databases.
        $this->dropTestTenantAccounts();

        // A test that captured the teardown give-up line must not silence the
        // next test's teardown (task T12).
        TestTenantDatabases::resetWriter();

        parent::tearDown();
    }

    /**
     * Refuse to run against anything but a MySQL database whose name ends in
     * "_testing".
     *
     * This runs after the application is created but before any test trait is
     * set up, so it trips before RefreshDatabase, a migration or any query can
     * touch the database. It is the last line of defence against a test run
     * wiping a development or production database.
     */
    protected function setUpTraits(): array
    {
        $this->guardTestDatabase();

        return parent::setUpTraits();
    }

    protected function guardTestDatabase(): void
    {
        $connection = (string) config('database.default');
        $driver = (string) config("database.connections.{$connection}.driver");
        $database = (string) config("database.connections.{$connection}.database");

        if ($driver !== 'mysql') {
            throw new RuntimeException(
                "Refusing to run tests: the default connection [{$connection}] uses driver [{$driver}], not mysql."
            );
        }

        if (! str_ends_with($database, '_testing')) {
            throw new RuntimeException(
                "Refusing to run tests: database [{$database}] does not end in _testing."
            );
        }
    }
}
