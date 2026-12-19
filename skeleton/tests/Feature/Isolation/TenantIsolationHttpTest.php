<?php

declare(strict_types=1);

use Illuminate\Cache\RedisStore;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use OpenTibbStack\Core\Access\PublicRoute;
use OpenTibbStack\Core\Exceptions\TenantDatabaseUnusable;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\RequireTenant;
use OpenTibbStack\Core\Tenancy\TenantCachePrefix;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use Tests\Isolation\Cases\TenantRowsIsolationCase;
use Tests\Isolation\CreatesIsolatedTenants;
use Tests\Support\RefreshesLandlordDatabase;
use Tests\Support\TestRedisKeyspace;

/*
 * Tenant isolation over real requests (Phase 1 task T7).
 *
 * The matrix proves the resource; this file proves the sentence the acceptance
 * check actually uses: "A request on tenant A's subdomain can never read tenant
 * B's rows". So these are requests, through the host gate in
 * OpenTibbStack\Core\Tenancy\ResolveTenant, in a sequence a real platform
 * serves: tenant A's host, then the central host, then tenant B's host, with
 * nothing reset in between.
 *
 * The probe route is registered in the test rather than shipped in
 * routes/web.php, for the same reason task T5 did it: every route has to declare
 * the permission it needs (AGENTS.md rule 15) and permissions arrive in Phase 2,
 * so Phase 1 ships no tenant route of its own.
 */

uses(RefreshesLandlordDatabase::class, CreatesIsolatedTenants::class);

/**
 * The path the probe route answers on. Under the tenant middleware, so a
 * request that holds no tenant gets the neutral not-found page.
 */
const T7_MARKERS_PATH = '/t7/markers';

/**
 * The path the session probe route answers on, in the `web` group so a session
 * actually starts (task T9).
 */
const T9_SESSION_PATH = '/t9/session';

/**
 * The session key the probe writes. One name, no tenant in it.
 */
const T9_SESSION_KEY = 'ots-t9-session-probe';

/**
 * Every key in the test keyspace that starts with one prefix.
 *
 * Reads only, and only under the suite's own prefix — the pattern goes through
 * the client, which applies the configured prefix to it as it does to any key,
 * so this cannot list a key written by a developer's own platform.
 *
 * @return list<string>
 */
function redisKeysStartingWith(string $prefix): array
{
    $keys = Redis::connection('cache')->command('keys', ['*']);

    if (! is_array($keys)) {
        return [];
    }

    $matching = [];

    foreach ($keys as $key) {
        if (is_string($key) && str_starts_with($key, $prefix)) {
            $matching[] = $key;
        }
    }

    return $matching;
}

beforeEach(function (): void {
    $this->createIsolatedTenants();
    $this->seedProbeMarkers();

    $case = new TenantRowsIsolationCase;

    // ots.public beside ots.tenant since Phase 2 task T7: every route declares
    // exactly one access rule, and this probe needs a tenant and no permission.
    Route::middleware([PublicRoute::ALIAS, RequireTenant::ALIAS])->get(T7_MARKERS_PATH, static function () use ($case): string {
        $tenant = Tenant::current();

        return $tenant === null ? 'no-tenant' : implode(',', $case->readAll($tenant));
    });
});

afterEach(function (): void {
    $this->cleanUpIsolatedTenants();
});

it('serves each tenant host only its own rows, across a sequence of requests', function (): void {
    [$tenantA, $tenantB] = $this->isolationTenants;

    $markerA = $this->markerFor($tenantA);
    $markerB = $this->markerFor($tenantB);

    $subdomainA = (string) $tenantA->getAttribute('subdomain');
    $subdomainB = (string) $tenantB->getAttribute('subdomain');

    // 1. Tenant A's host.
    $this->get("http://{$subdomainA}.ots.test".T7_MARKERS_PATH)
        ->assertOk()
        ->assertSee($markerA)
        ->assertDontSee($markerB);

    // Task T9: the tenant is given up when its request ends, so there is no
    // tenant current between requests. Before T9 these two lines asserted the
    // previous tenant was still current, which recorded the defect in passing.
    expect(Tenant::checkCurrent())->toBeFalse();

    // 2. The central host, with nothing reset in between. It holds no tenant,
    //    and since task T9 it forgets any tenant left current, so the
    //    tenant-only route there gets the neutral not-found page.
    $central = $this->get('http://ots.test'.T7_MARKERS_PATH);

    $central->assertNotFound()
        ->assertDontSee($markerA)
        ->assertDontSee($markerB);

    // 3. Tenant B's host. The same route, the same path, no reset: if anything
    //    of tenant A's connection had survived, this is where it would show.
    $this->get("http://{$subdomainB}.ots.test".T7_MARKERS_PATH)
        ->assertOk()
        ->assertSee($markerB)
        ->assertDontSee($markerA);

    expect(Tenant::checkCurrent())->toBeFalse();

    // 4. Back to tenant A, to prove the first answer was not luck of ordering.
    $this->get("http://{$subdomainA}.ots.test".T7_MARKERS_PATH)
        ->assertOk()
        ->assertSee($markerA)
        ->assertDontSee($markerB);
});

/*
 * The three tests below replace the task T7 tripwire that recorded the
 * stale-tenant defect — "a tenant stays current after its request has ended" —
 * which task T9 fixed. They are the stronger check that replaced it, never a
 * relaxation of it (AGENTS.md rule 27).
 *
 * The defect was that nothing gave the current tenant up: `ResolveTenant` had no
 * terminate step, and spatie forgets the tenant on Octane's `RequestTerminated`
 * event, which this skeleton does not install. Within one PHP process the tenant
 * of the last request was therefore still current, and a tenant-only route
 * reached afterwards on the central host — which held no tenant and switched
 * nothing — was served with the previous tenant's data.
 *
 * `ResolveTenant` now forgets on the central-host branch and in a `terminate()`
 * step, so what these assert is the correct behaviour: no tenant current once a
 * request has ended, every switched surface back on the central side, and the
 * neutral not-found page on the central host whatever ran before it.
 */

it('leaves no tenant current once a tenant request has ended', function (): void {
    [$tenantA] = $this->isolationTenants;

    $subdomainA = (string) $tenantA->getAttribute('subdomain');

    $this->get("http://{$subdomainA}.ots.test".T7_MARKERS_PATH)->assertOk();

    // Not only the container binding: every registered switch-tenant task has to
    // have run its forgetCurrent(), or the process still reaches that tenant's
    // data through a surface nobody looked at.
    expect(Tenant::checkCurrent())->toBeFalse()
        ->and(Tenant::current())->toBeNull();

    // The database connection goes back to its blank template, which refuses.
    expect(fn (): mixed => DB::connection(TenantConnection::NAME)->select('select 1'))
        ->toThrow(TenantDatabaseUnusable::class);

    // The cache and the session go back to the central prefix, not to the empty
    // string and not to the tenant's own.
    $cacheStore = app('cache')->store()->getStore();
    $sessionHandler = Session::driver()->getHandler();

    expect($cacheStore)->toBeInstanceOf(RedisStore::class)
        ->and($cacheStore->getPrefix())->toBe(TenantCachePrefix::CENTRAL)
        ->and($sessionHandler)->toBeInstanceOf(CacheBasedSessionHandler::class);
});

it('serves the central host the neutral not-found page after a tenant request', function (): void {
    // The exact scenario the T7 tripwire recorded as broken: tenant A's host,
    // then the tenant-only route on the central host with nothing reset.
    [$tenantA] = $this->isolationTenants;

    $subdomainA = (string) $tenantA->getAttribute('subdomain');

    $this->get("http://{$subdomainA}.ots.test".T7_MARKERS_PATH)->assertOk();

    $this->get('http://ots.test'.T7_MARKERS_PATH)
        ->assertNotFound()
        ->assertDontSee($this->markerFor($tenantA));
});

it('writes a tenant request\'s session under that tenant\'s prefix, not the central one', function (): void {
    // The ordering guard for ResolveTenant::terminate(). StartSession reaches a
    // request through the `web` group, so it is route middleware and terminates
    // before any global middleware: the session is written under the tenant's
    // own prefix, and only then does the prefix go back to central. If that ever
    // reverses, every tenant session lands in the central key space, and this
    // test is what says so.
    //
    // Asserted on the Redis keys rather than through a second request, because
    // the key is the thing the ordering decides and a cookie round trip would
    // add a second reason for the test to fail.
    [$tenantA] = $this->isolationTenants;

    $subdomainA = (string) $tenantA->getAttribute('subdomain');
    $marker = $this->markerFor($tenantA);

    Route::middleware(['web', PublicRoute::ALIAS, RequireTenant::ALIAS])
        ->get(T9_SESSION_PATH, static function () use ($marker): string {
            session()->put(T9_SESSION_KEY, $marker);

            return 'stored';
        });

    $this->get("http://{$subdomainA}.ots.test".T9_SESSION_PATH)
        ->assertOk()
        ->assertSee('stored');

    $tenantPrefix = TestRedisKeyspace::prefix().TenantCachePrefix::forTenant($tenantA);
    $centralPrefix = TestRedisKeyspace::prefix().TenantCachePrefix::CENTRAL;

    $underTenant = redisKeysStartingWith($tenantPrefix);
    $underCentral = redisKeysStartingWith($centralPrefix);

    expect($underTenant)->not->toBeEmpty()
        ->and($underCentral)->toBeEmpty();
});

it('refuses the tenant route on a host that holds no tenant', function (): void {
    // An unknown subdomain never reaches the route at all: the host gate
    // answers with the neutral not-found page (task T5).
    $this->get('http://nobody.ots.test'.T7_MARKERS_PATH)->assertNotFound();

    foreach ($this->isolationMarkers() as $marker) {
        $this->get('http://nobody.ots.test'.T7_MARKERS_PATH)->assertDontSee($marker);
    }
});
