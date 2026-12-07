<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\RequireTenant;
use Tests\Isolation\Cases\TenantRowsIsolationCase;
use Tests\Isolation\CreatesIsolatedTenants;
use Tests\Support\RefreshesLandlordDatabase;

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

beforeEach(function (): void {
    $this->createIsolatedTenants();
    $this->seedProbeMarkers();

    $case = new TenantRowsIsolationCase;

    Route::middleware(RequireTenant::ALIAS)->get(T7_MARKERS_PATH, static function () use ($case): string {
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

    expect(Tenant::current()?->getKey())->toBe($tenantA->getKey());

    // 2. The central host, with nothing reset in between. It holds no tenant
    //    and switches nothing (ResolveTenant lets a central host through
    //    untouched), so the only question is what the tenant-only route does
    //    there. See the test below for what this reveals.
    $central = $this->get('http://ots.test'.T7_MARKERS_PATH);

    $central->assertDontSee($markerB);

    // 3. Tenant B's host. The same route, the same path, no reset: if anything
    //    of tenant A's connection had survived, this is where it would show.
    $this->get("http://{$subdomainB}.ots.test".T7_MARKERS_PATH)
        ->assertOk()
        ->assertSee($markerB)
        ->assertDontSee($markerA);

    expect(Tenant::current()?->getKey())->toBe($tenantB->getKey());

    // 4. Back to tenant A, to prove the first answer was not luck of ordering.
    $this->get("http://{$subdomainA}.ots.test".T7_MARKERS_PATH)
        ->assertOk()
        ->assertSee($markerA)
        ->assertDontSee($markerB);
});

it('TRIPWIRE, known defect: a tenant stays current after its request has ended, until task T9', function (): void {
    // ## This test records a defect. Do not "fix" it by weakening it.
    //
    // It is a tripwire, not a specification. It asserts the behaviour as
    // measured in task T7, so that the behaviour cannot change unnoticed, and it
    // is expected to be **replaced** — not relaxed, not deleted — by a test of
    // the correct behaviour when task T9 fixes the request lifecycle. A change
    // that makes this test fail is very likely the fix landing; the answer is
    // then to delete this test and assert the correct behaviour below in its
    // place (AGENTS.md rule 27: a check is replaced by a stronger one, never
    // dropped or softened).
    //
    // ## The defect
    //
    // Nothing forgets the current tenant when a request ends: ResolveTenant has
    // no terminate hook, and spatie forgets the tenant on Octane's
    // RequestTerminated event, which this skeleton does not install. So within
    // one PHP process the tenant of the last request is still current, and a
    // tenant-only route reached afterwards on the central host — which holds no
    // tenant and switches nothing — is served with the previous tenant's data.
    //
    // Under PHP-FPM, which is how OTS runs (decision 0002), each request gets a
    // fresh process and this cannot be reached. It matters for anything that
    // serves more than one request per process: Octane, and any long-lived
    // worker. A queue worker is a separate case: a tenant-aware job makes its
    // own tenant current before it runs, but a job that opted out of tenancy
    // would inherit whatever the previous job left current.
    //
    // ## What the correct behaviour will be
    //
    // The current tenant is given up when the request that resolved it ends, so
    // that no later request, job or command in the same process inherits it.
    // Then: a request on the central host finds no current tenant whatever ran
    // before it, the tenant-only route there answers with the neutral not-found
    // page, and Tenant::checkCurrent() is false once a tenant request has
    // terminated. The replacement test asserts exactly that, and this one goes.
    //
    // Scheduled for task T9. Carried forward in CHANGELOG and in the MASTERPLAN
    // open items.
    [$tenantA] = $this->isolationTenants;

    $subdomainA = (string) $tenantA->getAttribute('subdomain');

    $this->get("http://{$subdomainA}.ots.test".T7_MARKERS_PATH)->assertOk();

    expect(Tenant::checkCurrent())->toBeTrue()
        ->and(Tenant::current()?->getKey())->toBe($tenantA->getKey());

    // The central host, with a tenant left current from the request before: the
    // tenant-only route answers instead of the neutral page, with tenant A's
    // marker in it.
    $this->get('http://ots.test'.T7_MARKERS_PATH)
        ->assertOk()
        ->assertSee($this->markerFor($tenantA));

    // And once the tenant is forgotten, the same request on the same host gets
    // the neutral not-found page, which is what a fresh process serves.
    Tenant::forgetCurrent();

    $this->get('http://ots.test'.T7_MARKERS_PATH)->assertNotFound();
});

it('refuses the tenant route on a host that holds no tenant', function (): void {
    // An unknown subdomain never reaches the route at all: the host gate
    // answers with the neutral not-found page (task T5).
    $this->get('http://nobody.ots.test'.T7_MARKERS_PATH)->assertNotFound();

    foreach ($this->isolationMarkers() as $marker) {
        $this->get('http://nobody.ots.test'.T7_MARKERS_PATH)->assertDontSee($marker);
    }
});
