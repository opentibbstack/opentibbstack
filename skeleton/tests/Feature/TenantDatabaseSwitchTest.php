<?php

declare(strict_types=1);

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Exceptions\StatementRefused;
use OpenTibbStack\Core\Exceptions\TenantDatabaseUnusable;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\SwitchTenantDatabase;
use OpenTibbStack\Core\Tenancy\TenancyServiceProvider;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use Spatie\Multitenancy\Contracts\IsTenant;
use Spatie\Multitenancy\Tasks\SwitchTenantTask;
use Spatie\Multitenancy\Tasks\TasksCollection;
use Tests\Isolation\CreatesIsolatedTenants;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * The tenant database connection, against two real tenant databases (Phase 1
 * deliverable 5, task T5b).
 *
 * The unit tests in the core package prove what is decided about a tenant row.
 * This file proves the decision reaches MySQL: that a query on the tenant
 * connection lands in the current tenant's own database, as that tenant's own
 * MySQL user, that nothing of one tenant's connection survives into another's,
 * and that the connection refuses to exist at all when no tenant is current.
 *
 * ## Moved onto the isolation harness in task T7
 *
 * Every test here was written in task T5b against Tests\Support\
 * CreatesTenantDatabases, which built two databases and two MySQL accounts with
 * hand-written CREATE USER and GRANT statements, because the command that
 * creates a tenant did not exist yet. It does now, so these tests run against
 * tenants built by OpenTibbStack\Core\Tenancy\CreateTenant through
 * Tests\Isolation\CreatesIsolatedTenants: the databases, the accounts and the
 * grants under test are the ones production code produces. Nothing was dropped
 * in the move; the assertions are the same ones, against stronger fixtures.
 *
 * The broad isolation matrix — every surface, every tenant pair, both
 * directions — lives in tests/Feature/Isolation/ (task T7). This file stays
 * narrow: it is about the switch-tenant task.
 */

uses(RefreshesLandlordDatabase::class, CreatesIsolatedTenants::class);

/**
 * A second switch-tenant task that fails, for the unwinding test. A named class
 * because TasksCollection builds its tasks from class names.
 */
final class T5bFailingSwitchTask implements SwitchTenantTask
{
    public const string MESSAGE = 'the second switch-tenant task failed';

    public function makeCurrent(IsTenant $tenant): void
    {
        throw new RuntimeException(self::MESSAGE);
    }

    public function forgetCurrent(): void {}
}

beforeEach(function (): void {
    [$this->tenantA, $this->tenantB] = $this->createIsolatedTenants();

    $this->seedProbeMarkers();

    $this->databaseA = (string) $this->tenantA->getAttribute('database');
    $this->databaseB = (string) $this->tenantB->getAttribute('database');
    $this->usernameA = (string) $this->tenantA->getAttribute('db_username');
    $this->usernameB = (string) $this->tenantB->getAttribute('db_username');
    $this->markerA = $this->markerFor($this->tenantA);
    $this->markerB = $this->markerFor($this->tenantB);
});

afterEach(function (): void {
    $this->cleanUpIsolatedTenants();
});

it('registers the switch-tenant task that moves the database connection', function (): void {
    // The database task is first, and stays first: the cache task (task T8) is
    // registered after it. What this file is about is the connection; the full
    // list is pinned in tests/Feature/TenancyConfigTest.php and in the isolation
    // coverage test.
    expect(config('multitenancy.switch_tenant_tasks'))->toContain(SwitchTenantDatabase::class)
        ->and(app(TasksCollection::class)->first())->toBeInstanceOf(SwitchTenantDatabase::class);
});

it('reads the current tenant database, as that tenant\'s own MySQL user', function (): void {
    $this->tenantA->makeCurrent();

    expect($this->liveTenantDatabase())->toBe($this->databaseA)
        ->and($this->liveTenantUser())->toBe($this->usernameA)
        ->and($this->probeMarkers())->toBe([$this->markerA]);
});

it('never reads the other tenant rows after switching', function (): void {
    $this->tenantA->makeCurrent();

    expect($this->probeMarkers())->toBe([$this->markerA]);

    $this->tenantB->makeCurrent();

    // The same query, with no database named anywhere in it. If the connection
    // had not moved, this would still be tenant A's row.
    expect($this->liveTenantDatabase())->toBe($this->databaseB)
        ->and($this->liveTenantUser())->toBe($this->usernameB)
        ->and($this->probeMarkers())->toBe([$this->markerB])
        ->and($this->probeMarkers())->not->toContain($this->markerA);
});

it('drops the open connection so no stale handle can survive a switch', function (): void {
    $this->tenantA->makeCurrent();

    $before = DB::connection(TenancyServiceProvider::CONNECTION);

    expect($before->getDatabaseName())->toBe($this->databaseA);

    $this->tenantB->makeCurrent();

    // A different object, not the same one re-pointed: the purge removed it
    // from the manager and the next use built a new one from configuration.
    expect(DB::connection(TenancyServiceProvider::CONNECTION))->not->toBe($before);
});

it('leaves the landlord connection where it was', function (): void {
    $landlordDatabase = DB::connection(LandlordMigrations::CONNECTION)->getDatabaseName();

    $this->tenantA->makeCurrent();

    expect(DB::connection(LandlordMigrations::CONNECTION)->getDatabaseName())->toBe($landlordDatabase)
        ->and(Tenant::query()->count())->toBe(2)
        ->and($landlordDatabase)->not->toBe($this->databaseA);
});

it('refuses the tenant connection when no tenant has been made current', function (): void {
    DB::connection(TenancyServiceProvider::CONNECTION);
})->throws(TenantDatabaseUnusable::class, 'reached with no current tenant');

it('returns to the fail-closed template when the tenant is forgotten', function (): void {
    $this->tenantA->makeCurrent();

    expect($this->liveTenantDatabase())->toBe($this->databaseA);

    $this->tenantA->forget();

    // The whole connection array is back to what config/database.php ships,
    // not just the three keys the task wrote.
    expect(config('database.connections.'.TenancyServiceProvider::CONNECTION))
        ->toBe(app(TenantConnection::class)->template())
        ->and(fn () => DB::connection(TenancyServiceProvider::CONNECTION))
        ->toThrow(TenantDatabaseUnusable::class);
});

it('blanks every per-tenant value on the template when the tenant is forgotten', function (string $key): void {
    $this->tenantA->makeCurrent();
    $this->tenantA->forget();

    expect(config('database.connections.'.TenancyServiceProvider::CONNECTION.'.'.$key))->toBe('');
})->with(['database', 'username', 'password']);

it('keeps the statement policy in front of the tenant connection after a switch', function (): void {
    // The purge drops the Connection object, so the policy has to be attached
    // again when the next one is resolved. That happens through the
    // ConnectionEstablished event (task T-A1), not through anything this task
    // does, and this is what proves the two fit together.
    $this->tenantA->makeCurrent();

    // The audit table does not exist in a tenant database. The refusal has to
    // arrive from the policy, before the driver is asked, rather than as a
    // missing-table error from MySQL.
    expect(fn () => DB::connection(TenancyServiceProvider::CONNECTION)->table(AuditEntry::TABLE)->delete())
        ->toThrow(StatementRefused::class);

    $this->tenantB->makeCurrent();

    expect(fn () => DB::connection(TenancyServiceProvider::CONNECTION)->table(AuditEntry::TABLE)->delete())
        ->toThrow(StatementRefused::class);
});

it('boots without re-reading live configuration once a tenant is current', function (): void {
    // Spatie makes the tenant current while the service providers boot, so by
    // the time a provider boots, live configuration may already hold a
    // tenant's own database name and credentials. The boot-time template check
    // reads the snapshot captured in register(), so it means the same thing
    // whichever order the two packages boot in.
    $this->tenantA->makeCurrent();

    expect(config('database.connections.'.TenancyServiceProvider::CONNECTION.'.database'))
        ->toBe($this->databaseA);

    // Booting the provider again, now, is what a reversed package order would
    // amount to. It does not throw, and it leaves both the snapshot and the
    // live connection alone.
    (new TenancyServiceProvider(app()))->boot(app(Repository::class));

    expect(app(TenantConnection::class)->template()['database'])->toBe('')
        ->and(config('database.connections.'.TenancyServiceProvider::CONNECTION.'.database'))
        ->toBe($this->databaseA)
        ->and($this->liveTenantDatabase())->toBe($this->databaseA);
});

it('still refuses a blank connection when the resolver is registered after a tenant is current', function (): void {
    $this->tenantA->makeCurrent();

    // Register the resolver again, now, with a tenant already current. It reads
    // the configuration it is handed when a connection is resolved, so this
    // changes nothing for tenant A...
    (new TenancyServiceProvider(app()))->boot(app(Repository::class));

    expect($this->liveTenantDatabase())->toBe($this->databaseA);

    // ...and still refuses the next blank resolution.
    $this->tenantA->forget();

    expect(fn () => DB::connection(TenancyServiceProvider::CONNECTION))
        ->toThrow(TenantDatabaseUnusable::class);
});

it('unwinds to the template when a later switch-tenant task fails', function (): void {
    app()->forgetInstance(TasksCollection::class);

    app()->singleton(TasksCollection::class, static fn (): TasksCollection => new TasksCollection([
        SwitchTenantDatabase::class,
        T5bFailingSwitchTask::class,
    ]));

    expect(fn () => $this->tenantA->makeCurrent())
        ->toThrow(RuntimeException::class, T5bFailingSwitchTask::MESSAGE);

    // No tenant is current: spatie binds the tenant only after every task has
    // run, and it calls forgetCurrent() on the tasks that did run.
    expect(Tenant::current())->toBeNull()
        ->and(config('database.connections.'.TenancyServiceProvider::CONNECTION.'.database'))->toBe('')
        ->and(fn () => DB::connection(TenancyServiceProvider::CONNECTION))
        ->toThrow(TenantDatabaseUnusable::class);
});

it('refuses a tenant row whose database name is not a usable identifier', function (): void {
    $broken = new Tenant;

    $broken->forceFill([
        'name' => 'Broken tenant',
        'subdomain' => 'broken',
        'database' => 'ots-tenant-broken',
        'db_username' => 'ots_t_broken',
        'db_password' => 'pw',
        'state' => TenantState::Active,
    ]);

    $broken->save();

    expect(fn () => $broken->makeCurrent())->toThrow(TenantDatabaseUnusable::class, 'not a usable identifier')
        // The refusal left the connection where it was: still the template.
        ->and(config('database.connections.'.TenancyServiceProvider::CONNECTION.'.database'))->toBe('');
});
