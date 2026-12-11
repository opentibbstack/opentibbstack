<?php

declare(strict_types=1);

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Database\ProvisioningConnection;
use OpenTibbStack\Core\Database\TenantAccountHost;
use OpenTibbStack\Core\Database\TenantDatabaseProvisioner;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use Tests\Support\CreatesTenantsForReal;
use Tests\Support\RefreshesLandlordDatabase;
use Tests\Support\TestTenantAccounts;
use Tests\Support\TestTenantDatabases;

/*
 * Dropping the throwaway MySQL accounts the suite creates (Phase 1 task T12).
 *
 * The account half of task T9b's database teardown, and the leak it closes is
 * the one the row-derived drop cannot see: `cleanUpRealTenants()` reads the
 * accounts to drop from the `tenants` rows that survived the test, so an account
 * whose row the test deleted, and an account created with no row at all, stayed
 * on the server after a green run.
 *
 * Every safety rule the database registry has is asserted here too: only names
 * this process registered are dropped, the name pattern is a second wall at the
 * drop, and nothing sweeps the server.
 */

uses(RefreshesLandlordDatabase::class, CreatesTenantsForReal::class);

beforeEach(function (): void {
    $this->prepareRealTenantCreation();
});

afterEach(function (): void {
    $this->cleanUpRealTenants();
});

/**
 * A provisioner whose `dropAccount()` always fails, for the retry cap.
 *
 * A subclass of the real one rather than a stand-in object, so the harness is
 * exercised through the type it actually depends on.
 */
function t12FailingProvisioner(): TenantDatabaseProvisioner
{
    $manager = static fn (): DatabaseManager => app(DatabaseManager::class);
    $connection = app(ProvisioningConnection::class);
    $host = app(TenantAccountHost::class);

    return new class($manager, $connection, $host, 'testing') extends TenantDatabaseProvisioner
    {
        public function dropAccount(string $account): void
        {
            throw new RuntimeException('refused on purpose');
        }
    };
}

it('drops an account whose tenant row the test deleted', function (): void {
    // The leak, exactly: the row is what the ordinary cleanup reads, and this
    // test deletes it, which is how tests/Feature/TenantOrphansRealTest.php
    // makes an orphan on purpose.
    $tenant = app(CreateTenant::class)->create('Registry Practice', 'registry-one');
    $account = (string) $tenant->getAttribute('db_username');

    $tenant->delete();

    expect($this->accountExists($account))->toBeTrue()
        ->and(TestTenantAccounts::names())->toContain($account);

    $this->dropTestTenantAccounts();

    expect($this->accountExists($account))->toBeFalse()
        ->and(TestTenantAccounts::names())->not->toContain($account);
});

it('never drops an account it did not register', function (): void {
    $account = $this->expectedAccount();

    // Created without going through occupyAccount(), so nothing registers it.
    TestTenantAccounts::reset();

    $this->provisioning()->statement(
        "CREATE USER IF NOT EXISTS '{$account}'@'%' IDENTIFIED BY 'ots-unregistered-testing'",
    );

    expect(TestTenantAccounts::names())->toBe([]);

    $this->dropTestTenantAccounts();

    expect($this->accountExists($account))->toBeTrue();

    // Left as this test found the server: dropped by hand, because the registry
    // is deliberately not the thing that found it.
    $this->provisioning()->statement("DROP USER IF EXISTS '{$account}'@'%'");
});

it('refuses to track a name it could never drop', function (): void {
    $remember = static function (): void {
        TestTenantAccounts::remember('root');
    };

    expect($remember)->toThrow(RuntimeException::class, 'not a throwaway tenant account name')
        ->and(TestTenantAccounts::names())->not->toContain('root');
});

it('never drops a name that does not match the pattern, even from inside the registry', function (): void {
    // The second wall. The registry refuses an off-pattern name when it is
    // remembered, so the only way to reach the dropper's own check is to put one
    // past it — which is what a future harness bug would do.
    $names = new ReflectionProperty(TestTenantAccounts::class, 'names');

    $names->setValue(null, ['root' => 0, 'ots_t_1_production' => 0]);

    $statements = [];

    DB::listen(static function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $this->dropTestTenantAccounts();

    // Forgotten rather than attempted: no DROP USER reached MySQL for either
    // name, and neither name is left behind to be retried.
    foreach ($statements as $statement) {
        expect($statement)->not->toContain('DROP USER');
    }

    expect(TestTenantAccounts::names())->toBe([]);
});

it('gives up on an account it cannot drop, and does not do it silently', function (): void {
    TestTenantAccounts::reset();

    // Captured rather than written to STDERR, so a green run prints nothing
    // while the message is still asserted (task T12). Tests\TestCase::tearDown()
    // puts the destination back.
    $written = [];

    TestTenantDatabases::writeWith(static function (string $line) use (&$written): void {
        $written[] = $line;
    });

    // DROP USER IF EXISTS succeeds for a name with no account behind it, so the
    // failure has to come from the provisioner itself.
    $account = $this->expectedAccount();
    TestTenantAccounts::remember($account);

    app()->instance(TenantDatabaseProvisioner::class, t12FailingProvisioner());

    $this->dropTestTenantAccounts();
    $this->dropTestTenantAccounts();

    expect(TestTenantAccounts::names())->toBe([$account])
        ->and(TestTenantAccounts::abandoned())->toBe([])
        ->and($written)->toBe([]);

    $this->dropTestTenantAccounts();

    expect(TestTenantAccounts::names())->toBe([])
        ->and(TestTenantAccounts::abandoned())->toBe([$account])
        ->and(TestTenantAccounts::MAX_DROP_ATTEMPTS)->toBe(3)
        ->and($written)->toHaveCount(1);

    expect($written[0])
        ->toContain('giving up on dropping MySQL account ['.$account.']')
        ->toContain('after 3 failed attempts');
});
