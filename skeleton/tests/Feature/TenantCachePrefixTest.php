<?php

declare(strict_types=1);

use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Session;
use OpenTibbStack\Core\Console\MigrationLock;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\SwitchTenantCache;
use OpenTibbStack\Core\Tenancy\SwitchTenantSession;
use OpenTibbStack\Core\Tenancy\TenantCachePrefix;
use Spatie\Multitenancy\Models\Tenant as VendorTenant;
use Tests\Support\RequiresRedis;

/*
 * The cache switch, as the framework performs it (Phase 1 task T8).
 *
 * The isolation matrix proves the surface with real tenants. This file proves
 * the mechanical facts that make the matrix's result mean what it says, and it
 * does so without provisioning anything: the switch-tenant task is handed tenant
 * models directly, so this file creates no database, no MySQL account and no
 * tenant row.
 *
 *  1. the task moves the live prefix of the default store, and resets it to the
 *     central prefix — not to the empty string;
 *  2. one tenant cannot read a key another tenant wrote under the same name;
 *  3. the migration lock store is untouched by all of it, so the lock key is the
 *     same string whether or not a tenant is current;
 *  4. a store that cannot be prefixed is refused rather than quietly shared.
 *
 * And two tests record a **measured defect**: the session does *not* ride the
 * cache store, because Laravel clones the repository and the repository clones
 * its store. Those two are written as the defect they are, in the shape task T7
 * used for the stale-tenant tripwire, and the session keeps a witnessed pending
 * entry in Tests\Isolation\IsolationRegistry until a task of its own lands.
 */

uses(RequiresRedis::class);

beforeEach(function (): void {
    $this->requireRedis();
});

afterEach(function (): void {
    // Leave the store where a process with no tenant should leave it. Two tests
    // below point cache.default at a store the task refuses on purpose, and the
    // refusal is their assertion, so a throw here is swallowed rather than
    // reported as a second failure for the same cause.
    try {
        forgetTenant();
    } catch (RuntimeException) {
        // The test that caused it has already asserted on it.
    }
});

/**
 * A tenant model with an id and nothing else. Enough for the cache task, which
 * reads the primary key and no other column, and deliberately not a provisioned
 * tenant: this file is about prefixes, not databases.
 */
function prefixProbeTenant(int $id): Tenant
{
    $tenant = new Tenant;
    $tenant->id = $id;

    return $tenant;
}

/**
 * Make a tenant current the way a request does, for the two surfaces this file
 * is about.
 *
 * The two tasks, in the order `multitenancy.switch_tenant_tasks` registers them.
 * Not the whole TasksCollection: that would run SwitchTenantDatabase as well,
 * which needs a provisioned tenant, and this file deliberately provisions
 * nothing.
 */
function switchTenant(Tenant $tenant): void
{
    app(SwitchTenantCache::class)->makeCurrent($tenant);
    app(SwitchTenantSession::class)->makeCurrent($tenant);
}

/**
 * Leave both surfaces where a process with no tenant should leave them.
 */
function forgetTenant(): void
{
    app(SwitchTenantCache::class)->forgetCurrent();
    app(SwitchTenantSession::class)->forgetCurrent();
}

/**
 * The live store behind `cache.default`.
 */
function liveCacheStore(): RedisStore
{
    $repository = app('cache')->store();

    expect($repository)->toBeInstanceOf(CacheRepository::class);

    $store = $repository->getStore();

    expect($store)->toBeInstanceOf(RedisStore::class);

    return $store;
}

it('moves the live cache prefix to the current tenant and back to the central one', function (): void {
    $task = app(SwitchTenantCache::class);

    $task->makeCurrent(prefixProbeTenant(7));

    expect(liveCacheStore()->getPrefix())->toBe('ots:t:7:')
        ->and(TenantCachePrefix::isTenantPrefix(liveCacheStore()->getPrefix()))->toBeTrue();

    $task->forgetCurrent();

    expect(liveCacheStore()->getPrefix())->toBe(TenantCachePrefix::CENTRAL)
        ->and(liveCacheStore()->getPrefix())->not->toBe('');
});

it('keeps one tenant from reading a key another tenant wrote under the same name', function (): void {
    // The prefix trap, live: ids 1 and 12, one key name, two reads. No database
    // anywhere in it.
    $task = app(SwitchTenantCache::class);
    $key = 'ots-prefix-probe';

    $task->makeCurrent(prefixProbeTenant(1));
    Cache::put($key, 'marker-tenant-1-end', 60);

    $task->makeCurrent(prefixProbeTenant(12));

    expect(Cache::get($key))->toBeNull();

    Cache::put($key, 'marker-tenant-12-end', 60);

    expect(Cache::get($key))->toBe('marker-tenant-12-end');

    $task->makeCurrent(prefixProbeTenant(1));

    expect(Cache::get($key))->toBe('marker-tenant-1-end');

    // With no tenant current, neither is visible.
    $task->forgetCurrent();

    expect(Cache::get($key))->toBeNull();

    // Remove exactly the two keys this test wrote, by name, under the prefix
    // each was written with. No pattern and no flush.
    $task->makeCurrent(prefixProbeTenant(1));
    Cache::forget($key);
    $task->makeCurrent(prefixProbeTenant(12));
    Cache::forget($key);
});

it('gives the session handler its own copy of the cache store, which is why it has its own task', function (): void {
    // The fact the session task exists for. The cache prefix cannot carry the
    // session with it: SessionManager::createCacheHandler() clones the cache
    // *repository*, and Illuminate\Cache\Repository::__clone() does
    // `$this->store = clone $this->store`, so the handler holds a copy and
    // nothing SwitchTenantCache does reaches it.
    //
    // Asserted rather than commented, because the day a framework release stops
    // cloning the store, SwitchTenantSession is setting a prefix on the same
    // object SwitchTenantCache already set — harmless, but this is where someone
    // finds out.
    $handler = Session::driver()->getHandler();

    expect($handler)->toBeInstanceOf(CacheBasedSessionHandler::class);

    $sessionStore = $handler->getCache()->getStore();

    expect($sessionStore)->not->toBe(liveCacheStore())
        ->and($sessionStore)->toBeInstanceOf(RedisStore::class);
});

it('keeps one tenant out of another tenant\'s session when the handler was built first', function (): void {
    // The long-lived process order: a queue worker or an Octane server resolves
    // the session once and then serves tenant after tenant. The handler is built
    // here, before any tenant is current, and must still follow each switch.
    $handler = Session::driver()->getHandler();

    expect($handler)->toBeInstanceOf(CacheBasedSessionHandler::class);

    $id = 'otsprefixprobesession';

    switchTenant(prefixProbeTenant(1));
    $handler->write($id, 'session-tenant-1-end');

    switchTenant(prefixProbeTenant(12));

    expect($handler->read($id))->toBe('');

    $handler->write($id, 'session-tenant-12-end');

    switchTenant(prefixProbeTenant(1));

    expect($handler->read($id))->toBe('session-tenant-1-end');

    forgetTenant();

    expect($handler->read($id))->toBe('');

    switchTenant(prefixProbeTenant(1));
    $handler->destroy($id);
    switchTenant(prefixProbeTenant(12));
    $handler->destroy($id);
});

it('keeps one tenant out of another tenant\'s session when the tenant was current first', function (): void {
    // The fresh-request order: the tenant is resolved by the middleware before
    // anything touches the session, so the handler is built while a tenant is
    // already current. Forgetting the resolved session instances is what puts
    // this test in that state, since the application under test has already
    // booted.
    app()->forgetInstance('session');
    app()->forgetInstance('session.store');
    Session::clearResolvedInstance('session');

    switchTenant(prefixProbeTenant(1));

    $handler = Session::driver()->getHandler();

    expect($handler)->toBeInstanceOf(CacheBasedSessionHandler::class);

    $id = 'otsprefixprobesession';

    $handler->write($id, 'session-tenant-1-end');

    switchTenant(prefixProbeTenant(12));

    expect($handler->read($id))->toBe('');

    switchTenant(prefixProbeTenant(1));

    expect($handler->read($id))->toBe('session-tenant-1-end');

    $handler->destroy($id);
});

it('gives the session the same prefix the cache has, for the same tenant', function (): void {
    // One tenant, one prefix, whichever resource it is: the two tasks read it
    // from the same place (TenantCachePrefix), so a tenant's keys are
    // recognisable as that tenant's wherever they sit.
    switchTenant(prefixProbeTenant(7));

    $handler = Session::driver()->getHandler();

    expect($handler)->toBeInstanceOf(CacheBasedSessionHandler::class);
    expect($handler->getCache()->getStore())->toBeInstanceOf(RedisStore::class);

    $sessionStore = $handler->getCache()->getStore();

    expect($sessionStore->getPrefix())->toBe('ots:t:7:')
        ->and($sessionStore->getPrefix())->toBe(liveCacheStore()->getPrefix());

    forgetTenant();

    expect($sessionStore->getPrefix())->toBe(TenantCachePrefix::CENTRAL)
        ->and($sessionStore->getPrefix())->not->toBe('');
});

it('leaves the migration lock store unprefixed whatever the tenant', function (): void {
    $task = app(SwitchTenantCache::class);

    $lockRepository = app('cache')->store(MigrationLock::STORE);

    expect($lockRepository)->toBeInstanceOf(CacheRepository::class);

    $lockStore = $lockRepository->getStore();

    expect($lockStore)->toBeInstanceOf(RedisStore::class)
        ->and($lockStore->getPrefix())->toBe('')
        ->and($lockStore)->not->toBe(liveCacheStore());

    $task->makeCurrent(prefixProbeTenant(7));

    expect($lockStore->getPrefix())->toBe('');

    $task->forgetCurrent();

    expect($lockStore->getPrefix())->toBe('');
});

it('refuses a default cache store it cannot prefix', function (): void {
    // A silent no-op here is one shared cache for every practice, so the task
    // throws instead. This is what catches a developer who sets CACHE_STORE=file
    // or array on a machine where RedisRequirements is relaxed.
    config(['cache.default' => 'array']);

    expect(function (): void {
        app(SwitchTenantCache::class)->makeCurrent(prefixProbeTenant(7));
    })->toThrow(RuntimeException::class, 'has no key prefix');
});

it('refuses to scope the lock store, even if it is made the default', function (): void {
    config(['cache.default' => MigrationLock::STORE]);

    expect(function (): void {
        app(SwitchTenantCache::class)->makeCurrent(prefixProbeTenant(7));
    })->toThrow(RuntimeException::class, MigrationLock::STORE);
});

it('refuses a tenant model that is not the OTS one', function (): void {
    // Spatie's own model satisfies IsTenant and carries no OTS primary key
    // discipline, so a prefix built from it would not be the one that names this
    // tenant's database and MySQL account.
    expect(function (): void {
        app(SwitchTenantCache::class)->makeCurrent(new VendorTenant);
    })->toThrow(RuntimeException::class, 'not the OTS landlord tenant model');
});
