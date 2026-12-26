<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Session\Middleware\StartSession;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Console\MigrationLock;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Queue\MakeQueueTenantAware;
use OpenTibbStack\Core\Queue\OtsRedisQueue;
use OpenTibbStack\Core\Tenancy\CentralDomain;
use OpenTibbStack\Core\Tenancy\CentralHosts;
use OpenTibbStack\Core\Tenancy\RequireTenant;
use OpenTibbStack\Core\Tenancy\ResolveTenant;
use OpenTibbStack\Core\Tenancy\SubdomainTenantFinder;
use OpenTibbStack\Core\Tenancy\SwitchTenantCache;
use OpenTibbStack\Core\Tenancy\SwitchTenantDatabase;
use OpenTibbStack\Core\Tenancy\SwitchTenantQueue;
use OpenTibbStack\Core\Tenancy\SwitchTenantSession;
use OpenTibbStack\Core\Tenancy\TenancyServiceProvider;
use OpenTibbStack\Core\Tenancy\TenantQueue;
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
 * on after T5, the database switch-tenant task after T5b, the cache and session
 * switch after T8, the queue and storage tasks are not — so that whoever turns
 * one on has to change a test and read why it was off.
 *
 * Task T8 added a third kind: the configuration the cache, the session and the
 * mandatory migration lock need in order to be what they claim to be. Those
 * assertions duplicate nothing — `RedisRequirements` refuses to boot on the same
 * values outside the local and testing environments, and this is what pins them
 * inside testing, where that guard is relaxed.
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

it('serves the central side on the central domain alone, which the suite pins', function (): void {
    // Phase 2 task T8 made the central host a list, and task T13 pinned it:
    // phpunit.xml sets OTS_CENTRAL_HOSTS to the tenant domain space with
    // force="true", because PHPUnit's <env> without force only sets a variable
    // that is not already set and Laravel loads .env immutably — so before the pin
    // a developer's .env reached the suite and failed fourteen tests whose
    // assertions are about the canonical host.
    //
    // What this test therefore proves is **what the suite is pinned to**, and not
    // what config/ots.php defaults to. The pinned value produces the same list and
    // the same canonical host as an unset one, which is the point of pinning that
    // value rather than another.
    expect(config()->has(CentralHosts::CONFIG_KEY))->toBeTrue()
        ->and(config(CentralHosts::CONFIG_KEY))->toBe('ots.test')
        ->and(app(CentralHosts::class)->all())->toBe(['ots.test'])
        ->and(app(CentralHosts::class)->canonical())->toBe('ots.test');
});

it('trusts the hosts it serves, and the tenant hosts under them', function (): void {
    // Trusted hosts are not the host rule (see bootstrap/app.php), but they are
    // built from the same list, and the patterns live on CentralHosts so this
    // can read them rather than re-deriving the shape here.
    expect(app(CentralHosts::class)->trustedHostPatterns())->toBe(['^(.+\.)?ots\.test$']);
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

it('switches the database connection, the cache, the session and the queue with the tenant, and nothing else yet', function (): void {
    // Four tasks after task T9: the database connection, the cache, the session
    // and the queue. The session has one of its own rather than riding the cache
    // because its handler holds a copy of the cache store, not the store (see
    // SwitchTenantSession). The file storage path lands with the task that can
    // also prove isolation for it (Phase 7), so a vendor task that covered it
    // without that proof is deliberately absent. Whoever turns the next one on
    // has to change this test and read why.
    expect(config('multitenancy.switch_tenant_tasks'))
        ->toBe([
            SwitchTenantDatabase::class,
            SwitchTenantCache::class,
            SwitchTenantSession::class,
            SwitchTenantQueue::class,
        ])
        ->and(app(TasksCollection::class)->all())->toHaveCount(4)
        ->and(app(TasksCollection::class)->first())->toBeInstanceOf(SwitchTenantDatabase::class);
});

it('scopes the queue through the OTS driver, which is what actually enforces it', function (): void {
    // SwitchTenantQueue above only writes configuration — what a plain
    // `queue:work` reads at start. It cannot be the enforcement: QueueManager
    // caches its connections and offers no way to purge one, so a value written
    // after a connection was resolved would be ignored by that connection. The
    // driver is the enforcement, and it is pinned here because swapping it back
    // to Laravel's own `redis` driver would leave every practice's jobs on one
    // list while the switch-tenant task still looked present.
    expect(config('queue.connections.redis.driver'))->toBe(OtsRedisQueue::DRIVER)
        ->and(OtsRedisQueue::DRIVER)->toBe('ots-redis')
        // And the configured queue name is the central one, so anything that
        // did reach the connection's baked-in default fails centrally rather
        // than onto a tenant.
        ->and(config('queue.connections.redis.queue'))->toBe(TenantQueue::CENTRAL)
        ->and(TenantQueue::CENTRAL)->toBe('ots-central');
});

it('registers the OTS action for job tenancy, not the package default', function (): void {
    // The package's own action deletes a refused job before throwing, and
    // Job::fail() is a no-op on a deleted job — so a refused job would leave no
    // failed_jobs row, fire no JobFailed event and run no failed() callback.
    expect(config('multitenancy.actions.make_queue_tenant_aware_action'))
        ->toBe(MakeQueueTenantAware::class)
        ->and(config('multitenancy.queues_are_tenant_aware_by_default'))->toBeTrue()
        // Both override lists stay empty: every entry in them is an isolation
        // exception that has to be argued for in review.
        ->and(config('multitenancy.tenant_aware_jobs'))->toBe([])
        ->and(config('multitenancy.not_tenant_aware_jobs'))->toBe([]);
});

it('keeps the cache, the session and the queue off the shared database drivers', function (): void {
    // The database drivers would put one practice's cache entries, session and
    // job payloads in the landlord database, where another practice's request
    // reaches them (AGENTS.md rule 8). The queue is `sync` in the test suite
    // because job tenancy is task T9's; what is pinned here is that it is not
    // `database`.
    expect(config('cache.default'))->toBe('redis')
        ->and(config('session.driver'))->toBe('redis')
        ->and(config('queue.default'))->not->toBe('database')
        ->and(config('cache.stores.failover'))->toBeNull()
        ->and(config('queue.connections.failover'))->toBeNull();
});

it('keeps the migration lock on its own unprefixed Redis store', function (): void {
    // Laravel builds a lock key as the store's prefix plus the lock name, and
    // SwitchTenantCache moves the default store's prefix with the tenant. The
    // lock therefore lives on a store of its own whose prefix is empty and
    // which nothing switches, so two app servers compute one key (task T8).
    expect(config('cache.stores.'.MigrationLock::STORE.'.driver'))->toBe('redis')
        ->and(config('cache.stores.'.MigrationLock::STORE.'.prefix'))->toBe('')
        ->and(config('cache.stores.'.MigrationLock::STORE.'.connection'))->toBe(MigrationLock::CONNECTION)
        ->and(MigrationLock::STORE)->not->toBe(config('cache.default'));
});

it('keeps sessions in the same Redis database as the cache', function (): void {
    // Which Redis database the keys sit in, not who can read them: isolation is
    // SwitchTenantSession's, and it works on whichever connection the handler
    // uses. Left unset this would be the default connection, which is database 0
    // while the cache is in database 1.
    expect(config('session.connection'))->toBe(config('cache.stores.'.config('cache.default').'.connection'));
});

it('takes no phpredis dependency', function (): void {
    // predis is the approved client and is pure PHP, so a host that can run OTS
    // can reach Redis with no extension installed.
    expect(config('database.redis.client'))->toBe('predis');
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
