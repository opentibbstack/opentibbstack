<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Session\Middleware\StartSession;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\CentralDomain;
use OpenTibbStack\Core\Tenancy\RequireTenant;
use OpenTibbStack\Core\Tenancy\ResolveTenant;
use OpenTibbStack\Core\Tenancy\SubdomainTenantFinder;
use OpenTibbStack\Core\Tenancy\SwitchTenantDatabase;
use OpenTibbStack\Core\Tenancy\TenancyServiceProvider;
use Pdo\Mysql;
use Spatie\Multitenancy\Contracts\IsTenant;
use Spatie\Multitenancy\Tasks\PrefixCacheTask;
use Spatie\Multitenancy\Tasks\SwitchRouteCacheTask;
use Spatie\Multitenancy\Tasks\SwitchTenantDatabaseTask;
use Spatie\Multitenancy\Tasks\TasksCollection;
use Spatie\Multitenancy\TenantFinder\TenantFinder;

/*
 * The tenancy configuration set in Phase 1 tasks T2 and T3.
 *
 * Two kinds of assertion live here. The first kind pins the values that keep
 * the two sides apart: both connections named, never the default, and the
 * tenant connection a template with no database and no credentials of its own
 * (AGENTS.md rule 5, decision 0003). The second kind pins what is wired and
 * what is deliberately still inert — the subdomain finder and the host rule are
 * on after T5, the database switch-tenant task after T5b, the cache, session,
 * queue and storage tasks are not — so that whoever turns one on has to change
 * a test and read why it was off.
 */

it('names both sides of the tenancy explicitly', function (): void {
    expect(config('multitenancy.landlord_database_connection_name'))->toBe(LandlordMigrations::CONNECTION)
        ->and(config('multitenancy.tenant_database_connection_name'))->toBe(TenancyServiceProvider::CONNECTION)
        ->and(LandlordMigrations::CONNECTION)->not->toBe(TenancyServiceProvider::CONNECTION);
});

it('configures the tenant connection as a mysql template', function (): void {
    $connection = config('database.connections.'.TenancyServiceProvider::CONNECTION);

    expect($connection)->toBeArray()
        ->and($connection['driver'])->toBe('mysql')
        ->and($connection['strict'])->toBeTrue();
});

it('turns multi-statement execution off on both connections', function (string $connection): void {
    // A connect-time flag, so it has to be in the options rather than set
    // later. With it off, a second statement cannot travel in one string at
    // all: the statement policy's own separator rule (AGENTS.md rule 20) is
    // then the second of two walls rather than the only one. Proved end to end
    // in tests/Feature/StatementPolicyConnectionTest.php.
    $options = config('database.connections.'.$connection.'.options');

    expect($options)->toBeArray()
        ->and($options)->toHaveKey(Mysql::ATTR_MULTI_STATEMENTS)
        ->and($options[Mysql::ATTR_MULTI_STATEMENTS])->toBeFalse();
})->with([LandlordMigrations::CONNECTION, TenancyServiceProvider::CONNECTION]);

it('holds no tenant database name and no tenant credentials in configuration', function (string $key): void {
    // Each tenant has its own database and its own MySQL user, which come from
    // the tenant row through the switch-tenant task. A value here would be a
    // shared fallback that hides a missing tenant.
    expect(config('database.connections.'.TenancyServiceProvider::CONNECTION.'.'.$key))->toBe('');
})->with(['database', 'username', 'password']);

it('takes no tenant credentials from the environment', function (string $variable): void {
    expect(env($variable))->toBeNull();
})->with(['DB_TENANT_DATABASE', 'DB_TENANT_USERNAME', 'DB_TENANT_PASSWORD']);

it('resolves a tenant from the subdomain through the OTS finder', function (): void {
    // Spatie's own DomainTenantFinder matches a `domain` column against the
    // whole host. OTS stores one `subdomain` label and resolves it under the
    // central domain, from the Host header only (task T5).
    expect(config('multitenancy.tenant_finder'))->toBe(SubdomainTenantFinder::class)
        ->and(app(TenantFinder::class))->toBeInstanceOf(SubdomainTenantFinder::class);
});

it('names the central domain the tenant subdomains sit under', function (): void {
    // There is no default: TenancyServiceProvider refuses to boot without a
    // usable value, which TenancyServiceProviderTest proves.
    expect(config(CentralDomain::CONFIG_KEY))->toBe('ots.test')
        ->and(app(CentralDomain::class)->domain)->toBe('ots.test');
});

it('applies the host rule to every route, with one exemption', function (): void {
    // The host rule lives in one middleware, prepended to the global stack, so
    // it runs before routing, the session and any cookie. The exemption is the
    // exact health path.
    expect(ResolveTenant::HEALTH_PATH)->toBe('up')
        ->and(app(Kernel::class)->getGlobalMiddleware()[0])->toBe(ResolveTenant::class);
});

it('registers the tenant route middleware ahead of the session', function (): void {
    // A refused tenant route must not start a session or set a cookie, and the
    // priority list is what Laravel sorts a route's middleware by, so the
    // guarantee is pinned there rather than in each route group.
    $priority = app(Kernel::class)->getMiddlewarePriority();

    expect(app('router')->getMiddleware())->toHaveKey(RequireTenant::ALIAS)
        ->and(app('router')->getMiddleware()[RequireTenant::ALIAS])->toBe(RequireTenant::class)
        ->and($priority)->toContain(RequireTenant::class)
        ->and(array_search(RequireTenant::class, $priority, true))
        ->toBeLessThan(array_search(StartSession::class, $priority, true));
});

it('switches the database connection with the tenant, and nothing else yet', function (): void {
    // One task after task T5b. The cache, the session, the queue and the file
    // storage path each land with the task that can also prove isolation for
    // them (tasks T8 and T9, and Phase 7 for storage), so a vendor task that
    // covered one of them without that proof is deliberately absent. Whoever
    // turns the next one on has to change this test and read why.
    expect(config('multitenancy.switch_tenant_tasks'))->toBe([SwitchTenantDatabase::class])
        ->and(app(TasksCollection::class)->all())->toHaveCount(1)
        ->and(app(TasksCollection::class)->first())->toBeInstanceOf(SwitchTenantDatabase::class);
});

it('does not use the vendor switching tasks', function (string $vendorTask): void {
    // SwitchTenantDatabaseTask sets only the database name, and in OTS each
    // tenant also has its own MySQL user (decision 0003). PrefixCacheTask and
    // SwitchRouteCacheTask belong to tasks OTS has not written yet.
    expect(config('multitenancy.switch_tenant_tasks'))->not->toContain($vendorTask);
})->with([
    SwitchTenantDatabaseTask::class,
    PrefixCacheTask::class,
    SwitchRouteCacheTask::class,
]);

it('makes queued jobs tenant aware by default', function (): void {
    expect(config('multitenancy.queues_are_tenant_aware_by_default'))->toBeTrue()
        ->and(config('multitenancy.tenant_aware_jobs'))->toBe([])
        ->and(config('multitenancy.not_tenant_aware_jobs'))->toBe([]);
});

it('points at the OTS landlord tenant model', function (): void {
    // Spatie's own model carries no casts, so it would hand the switch-tenant
    // task the encrypted password as the password. TenancyServiceProvider
    // refuses to boot on anything but this model or a subclass of it; that
    // assertion is proved in TenancyServiceProviderTest.
    expect(config('multitenancy.tenant_model'))->toBe(Tenant::class)
        ->and(app(IsTenant::class))->toBeInstanceOf(Tenant::class);
});

it('matches a tenant on the command line by id and subdomain only', function (): void {
    // Everything else is a credential, infrastructure, or a status word that
    // would select many tenants at once.
    expect(config('multitenancy.tenant_artisan_search_fields'))->toBe(['id', 'subdomain']);
});
