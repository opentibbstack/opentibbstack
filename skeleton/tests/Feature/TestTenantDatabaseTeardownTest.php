<?php

declare(strict_types=1);

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Database\ProvisioningConnection;
use OpenTibbStack\Core\Database\StatementPolicy;
use OpenTibbStack\Core\Database\TestTenantDatabaseTeardown;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use OpenTibbStack\Core\Tenancy\TenantNames;
use Tests\Support\CreatesTenantsForReal;
use Tests\Support\RefreshesLandlordDatabase;
use Tests\Support\TestTenantDatabases;

/*
 * Dropping the throwaway tenant databases the suite creates (Phase 1 task T9b,
 * accepted proposal 0002 option D).
 *
 * `DROP DATABASE` is refused on every guarded connection under every bypass
 * purpose but one. This file is the specification of that one: what it drops,
 * and the far longer list of what it refuses. The refusals run against the real
 * provisioning connection, so a guard that let something through would reach
 * MySQL — which is why every refusal here names a database that must never be
 * dropped, including the landlord database this very test is using.
 *
 * The accepting path is also the proof that the two walls agree: the statement
 * `TestTenantDatabaseTeardown` builds travels through `StatementPolicy` on its
 * way to the driver, so a whole-statement pattern that did not match the
 * statement — different quoting, say — would fail here with a refusal rather
 * than passing silently.
 */

uses(RefreshesLandlordDatabase::class, CreatesTenantsForReal::class);

beforeEach(function (): void {
    $this->prepareRealTenantCreation();
});

afterEach(function (): void {
    $this->cleanUpRealTenants();
});

/**
 * The teardown service, built for one environment.
 *
 * Built by hand rather than resolved, because the environment is the first
 * guard and the container's instance always carries `testing` here. Everything
 * else — the connection, the policy — is the application's own, so a refusal
 * that only happened with a stub would not count.
 */
function t9bTeardown(string $environment = 'testing'): TestTenantDatabaseTeardown
{
    return new TestTenantDatabaseTeardown(
        static fn (): DatabaseManager => app(DatabaseManager::class),
        app(ProvisioningConnection::class),
        app(StatementPolicy::class),
        $environment,
    );
}

// --- What it drops ----------------------------------------------------------

it('drops a throwaway tenant database the suite created', function (): void {
    $tenant = app(CreateTenant::class)->create('Teardown Practice', 'teardown-one');
    $database = (string) $tenant->getAttribute('database');

    expect($database)->toEndWith('_testing')
        ->and($this->databaseExists($database))->toBeTrue();

    t9bTeardown()->dropTestTenantDatabase($database);

    expect($this->databaseExists($database))->toBeFalse();
});

it('leaves no database behind once the harness has cleaned up', function (): void {
    // The leak this task closes, asserted inside a test body rather than
    // against another test's teardown: create for real, clean up the way every
    // real-tenant test does, and look at the server.
    $tenant = app(CreateTenant::class)->create('Cleaned Practice', 'teardown-two');
    $database = (string) $tenant->getAttribute('database');

    expect($this->databaseExists($database))->toBeTrue();

    $this->cleanUpRealTenants();

    expect($this->databaseExists($database))->toBeFalse()
        ->and($this->tablesIn($database))->toBe([])
        ->and(TestTenantDatabases::names())->toBe([]);
});

it('drops a database whose id came from AUTO_INCREMENT and not from the harness', function (): void {
    // The shape of tests/Feature/CreateTenantTest.php:150-173: one
    // prepareRealTenantCreation(), two creations. The second tenant's id is the
    // first plus one, handed out by AUTO_INCREMENT, so nothing allocated it and
    // the only record that its database exists is the statement that created
    // it.
    $create = app(CreateTenant::class);

    $first = $create->create('First Of Two Practice', 'teardown-pair-one');
    $second = $create->create('Second Of Two Practice', 'teardown-pair-two');

    $firstDatabase = (string) $first->getAttribute('database');
    $secondDatabase = (string) $second->getAttribute('database');

    expect($secondDatabase)->not->toBe($firstDatabase)
        ->and((int) $second->getKey())->toBe((int) $first->getKey() + 1)
        ->and($this->databaseExists($firstDatabase))->toBeTrue()
        ->and($this->databaseExists($secondDatabase))->toBeTrue();

    $this->cleanUpRealTenants();

    expect($this->databaseExists($firstDatabase))->toBeFalse()
        ->and($this->databaseExists($secondDatabase))->toBeFalse()
        ->and(TestTenantDatabases::names())->toBe([]);
});

it('tracks a database it created under an id it did not allocate', function (): void {
    // The same defect from the other side: the registry is asserted directly,
    // so a failure names the missing bookkeeping rather than the surviving
    // database.
    $create = app(CreateTenant::class);

    $first = $create->create('Tracked First Practice', 'teardown-tracked-one');
    $second = $create->create('Tracked Second Practice', 'teardown-tracked-two');

    $allocated = $this->expectedDatabase();

    expect((string) $first->getAttribute('database'))->toBe($allocated)
        ->and((string) $second->getAttribute('database'))->not->toBe($allocated)
        ->and(TestTenantDatabases::names())
        ->toContain((string) $first->getAttribute('database'))
        ->toContain((string) $second->getAttribute('database'));
});

it('drops a database that no tenant row points at any more', function (): void {
    // tests/Feature/TenantOrphansRealTest.php deletes its row on purpose, so
    // teardown cannot read the name off the row. It reads the names this
    // process allocated instead, which is what makes this case work.
    $tenant = app(CreateTenant::class)->create('Rowless Practice', 'teardown-three');
    $database = (string) $tenant->getAttribute('database');

    $tenant->delete();

    expect(Tenant::query()->count())->toBe(0);

    $this->cleanUpRealTenants();

    expect($this->databaseExists($database))->toBeFalse();
});

it('runs exactly one statement to drop one database', function (): void {
    $tenant = app(CreateTenant::class)->create('Single Statement Practice', 'teardown-four');
    $database = (string) $tenant->getAttribute('database');

    // DB::listen rather than a connection's own query log: the teardown
    // service prepares the provisioning connection, which purges it, so a log
    // enabled on the connection object beforehand would be enabled on an
    // instance that is thrown away. The listener lives on the event dispatcher
    // and sees every statement on every connection, which is the stronger
    // assertion anyway.
    $executed = [];

    DB::listen(static function (QueryExecuted $query) use (&$executed): void {
        $executed[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
    });

    t9bTeardown()->dropTestTenantDatabase($database);

    expect($executed)->toHaveCount(1)
        ->and($executed[0]['sql'])->toBe('DROP DATABASE IF EXISTS `'.$database.'`')
        ->and($executed[0]['bindings'])->toBe([])
        ->and($this->databaseExists($database))->toBeFalse();
});

it('does nothing when the database is already gone', function (): void {
    // IF EXISTS, because teardown runs on paths where it is not known how far
    // creation got. Dropping twice is the cheapest way to assert that.
    $tenant = app(CreateTenant::class)->create('Twice Practice', 'teardown-five');
    $database = (string) $tenant->getAttribute('database');

    t9bTeardown()->dropTestTenantDatabase($database);
    t9bTeardown()->dropTestTenantDatabase($database);

    expect($this->databaseExists($database))->toBeFalse();
});

// --- What it refuses --------------------------------------------------------

it('refuses to drop anything outside the testing environment', function (string $environment): void {
    // The environment is checked before the name, so the name here is one the
    // pattern would otherwise accept.
    $drop = static function () use ($environment): void {
        t9bTeardown($environment)->dropTestTenantDatabase('ots_t_1_testing');
    };

    expect($drop)->toThrow(
        RuntimeException::class,
        'the environment is ['.$environment.'], not testing',
    );
})->with(['local', 'staging', 'production']);

it('refuses every name that is not a throwaway tenant database', function (string $database): void {
    // Run against the real provisioning connection and the real landlord
    // database: if a guard let one of these through, the server would lose it.
    $drop = static function () use ($database): void {
        t9bTeardown()->dropTestTenantDatabase($database);
    };

    expect($drop)->toThrow(RuntimeException::class, 'not a throwaway tenant database name');
})->with([
    'the landlord database' => ['ots_landlord'],
    'the landlord test database' => ['ots_testing'],
    'a production tenant database' => ['ots_t_1'],
    'a non-numeric id' => ['ots_t_abc_testing'],
    'a suffixed name' => ['ots_t_1_testing_x'],
    'a prefixed name' => ['x_ots_t_1_testing'],
    'no id at all' => ['ots_t__testing'],
    'empty' => [''],
    'the mysql database' => ['mysql'],
    'information_schema' => ['information_schema'],
    'a trailing newline' => ["ots_t_1_testing\n"],
    'a leading newline' => ["\nots_t_1_testing"],
    'surrounding whitespace' => [' ots_t_1_testing '],
    'a backtick ending the identifier' => ['ots_t_1_testing`'],
    'an injected second statement' => ['ots_t_1_testing`; DROP DATABASE `ots_landlord'],
    'an injected statement with a comment' => ['ots_t_1_testing`; -- '],
    'a wildcard' => ['ots_t_%_testing'],
    'uppercase' => ['OTS_T_1_TESTING'],
]);

it('refuses a real tenant database name read from a tenants row', function (): void {
    // A production-shaped name, from a row, through the model: the suffix is
    // what authorises a drop, and a tenant row in a real deployment carries
    // none. The row is seeded rather than created, because provisioning in the
    // testing environment refuses a name that is not throwaway.
    $tenant = new Tenant;

    $tenant->forceFill([
        'id' => 4242,
        // tenants.name is encrypted data (decision 0015). A made-up practice
        // name, written and never read back.
        'name' => 'Production Shaped Practice',
        'subdomain' => 'production-shaped',
        'database' => TenantNames::PREFIX.'4242',
        'db_username' => TenantNames::PREFIX.'4242',
        'db_password' => str_repeat('a', 32),
        'state' => TenantState::Active,
    ]);

    $tenant->save();

    $fromRow = (string) Tenant::query()->findOrFail(4242)->getAttribute('database');

    expect($fromRow)->toBe('ots_t_4242')
        ->and(static function () use ($fromRow): void {
            t9bTeardown()->dropTestTenantDatabase($fromRow);
        })->toThrow(RuntimeException::class, 'not a throwaway tenant database name');
});

// --- The record of what this process created --------------------------------

it('records a database from the statement that created it, and records nothing else', function (): void {
    // The listener is the completeness guarantee: it is what makes a second
    // tenant in one test, whose id came from AUTO_INCREMENT, droppable. The
    // registry is cleared first so these assertions are about the listener and
    // not about the name the harness allocated in beforeEach.
    $database = $this->expectedDatabase();
    $connection = $this->provisioning();

    TestTenantDatabases::reset();

    $connection->statement(
        "CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",
    );

    expect(TestTenantDatabases::names())->toBe([$database]);

    // An idempotent create succeeds whether or not it created anything, so it
    // is no evidence of creation and is deliberately not recorded.
    TestTenantDatabases::reset();

    $connection->statement(
        "CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",
    );

    expect(TestTenantDatabases::names())->toBe([]);

    // Nor is any other statement, including one that names the database.
    $connection->statement("CREATE TABLE `{$database}`.`probe` (`id` int)");
    $connection->select('select schema_name from information_schema.schemata where schema_name = ?', [$database]);

    expect(TestTenantDatabases::names())->toBe([]);

    // Put it back, so teardown drops what this test created.
    TestTenantDatabases::remember($database);
});

it('gives up on a database it cannot drop, and does not do it silently', function (): void {
    TestTenantDatabases::reset();

    // The give-up line is captured rather than written to STDERR, so a green run
    // of this suite prints nothing while the message itself is still asserted
    // (task T12). Tests\TestCase::tearDown() puts the destination back, and
    // every caller that has not swapped it still writes to STDERR.
    $written = [];

    TestTenantDatabases::writeWith(static function (string $line) use (&$written): void {
        $written[] = $line;
    });

    // A name, and no database: this test is about the bookkeeping, and the drop
    // never reaches MySQL.
    $database = $this->expectedDatabase();
    TestTenantDatabases::remember($database);

    // A real teardown service that refuses everything. The production
    // environment guard is the way to get one, which is also a second proof
    // that the guard holds.
    app()->instance(TestTenantDatabaseTeardown::class, t9bTeardown('production'));

    $this->dropTestTenantDatabases();

    expect(TestTenantDatabases::names())->toBe([$database])
        ->and(TestTenantDatabases::abandoned())->toBe([])
        ->and($written)->toBe([]);

    $this->dropTestTenantDatabases();

    expect(TestTenantDatabases::names())->toBe([$database])
        ->and(TestTenantDatabases::abandoned())->toBe([])
        ->and($written)->toBe([]);

    // The third failure is the last. The name is given up on, and the giving up
    // is recorded here as well as written where give-up lines go — never thrown,
    // which would replace the result of whatever test's teardown it happened in.
    $this->dropTestTenantDatabases();

    expect(TestTenantDatabases::names())->toBe([])
        ->and(TestTenantDatabases::abandoned())->toBe([$database])
        ->and(TestTenantDatabases::MAX_DROP_ATTEMPTS)->toBe(3)
        ->and($written)->toHaveCount(1);

    expect($written[0])
        ->toContain('giving up on dropping database ['.$database.']')
        ->toContain('after 3 failed attempts')
        ->toContain('scripts/clean-test-databases.ps1');
});

it('leaves the give-up line on STDERR for every caller that has not captured it', function (): void {
    // The capture above must be a test-only swap and not the behaviour a real
    // leak gets, so the default destination is asserted on the state rather than
    // by provoking a write: provoking one here would print the very line task
    // T12 removed from a green run.
    TestTenantDatabases::writeWith(static function (string $line): void {
        // Never called. Swapped only so the reset below has something to undo.
    });

    TestTenantDatabases::resetWriter();

    $writer = new ReflectionProperty(TestTenantDatabases::class, 'writer');

    expect($writer->getValue())->toBeNull();
});

it('refuses to track a name it could never drop', function (): void {
    // The registry carries the same pattern, so a harness bug is a failure at
    // the point the name is allocated rather than a silent no-op at teardown.
    $remember = static function (): void {
        TestTenantDatabases::remember('ots_landlord');
    };

    expect($remember)->toThrow(RuntimeException::class, 'not a throwaway tenant database name')
        ->and(TestTenantDatabases::names())->not->toContain('ots_landlord');
});
