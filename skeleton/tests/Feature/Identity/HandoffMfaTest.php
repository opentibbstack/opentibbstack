<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use OpenTibbStack\Core\Access\BuiltInRoles;
use OpenTibbStack\Core\Access\PracticeRoute;
use OpenTibbStack\Core\Access\RequirePermission;
use OpenTibbStack\Core\Identity\HandoffToken;
use OpenTibbStack\Core\Identity\TotpFactor;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Models\Tenant\Role;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use Tests\Support\CleansLandlordRows;
use Tests\Support\CreatesTenantsForReal;
use Tests\Support\HandoffFixtures;
use Tests\Support\RecoveryFixtures;
use Tests\Support\TenantRoleRowsInTests;
use Tests\Support\TotpFixtures;

/*
 * MASTERPLAN Phase 2 acceptance check: "A practice user without MFA cannot
 * reach tenant data" (deliverables 3 and 5, decision 0024, task T10).
 *
 * The central half has been true since task T14: `SignInSession::complete()`
 * refuses an account with no confirmed factor, so nobody reaches a central
 * session without one. This file is the **practice** half, over a tenant that
 * really exists, with real roles and real grant rows, because "tenant data" is
 * a row in a tenant database and nothing else.
 *
 * The chain it proves, in order:
 *
 *  1. no central session, no token;
 *  2. a pending session — password accepted, factor not — is not a central
 *     session and gets no token either;
 *  3. no token, no practice session, and an `ots.can` route then reads **nothing
 *     at all** from the tenant database;
 *  4. a factor removed *after* the token was minted still refuses, because the
 *     credential version moved;
 *  5. and when every step is honest, the gate accepts and the rows come back —
 *     which is what makes the four refusals above refusals of something that
 *     works.
 *
 * The `ots.can` route is a probe registered in this file, at a path PR B does
 * not use, because PR A registers no route. That is the precedent MASTERPLAN set
 * for Phase 1 task T10's state matrix: what is proven is the gate on a real
 * tenant, not a screen.
 */

uses(
    CleansLandlordRows::class,
    CreatesTenantsForReal::class,
    TotpFixtures::class,
    RecoveryFixtures::class,
    HandoffFixtures::class,
);

beforeEach(function (): void {
    $this->prepareRealTenantCreation();

    Route::middleware(RequirePermission::ALIAS.':core.memberships.view')
        ->get('/t10mfa/rows', static fn (): string => 'rows:'.Role::query()->count());

    Route::middleware(PracticeRoute::ALIAS)
        ->get('/t10mfa/inside', static fn (): string => 'inside');
});

afterEach(function (): void {
    $this->cleanUpRealTenants();
});

/**
 * One real practice, created the way an operator creates one.
 */
function t10MfaTenant(string $subdomain = 'handoverhouse'): Tenant
{
    return app(CreateTenant::class)->create('Handover Practice', $subdomain);
}

/**
 * How many statements this block ran on the tenant connection.
 */
function t10MfaTenantQueries(Closure $block): int
{
    $count = 0;

    DB::listen(static function (QueryExecuted $query) use (&$count): void {
        if ($query->connectionName === TenantConnection::NAME) {
            $count++;
        }
    });

    $block();

    return $count;
}

it('issues no token when nobody is signed in centrally', function (): void {
    $tenant = t10MfaTenant();
    $identity = $this->totpIdentity();

    $membership = $this->handoffMembership($identity, $tenant);

    expect($this->handoffStart($membership))->toBeNull()
        ->and(HandoffToken::query()->count())->toBe(0);
});

it('issues no token from a session that has only passed a password', function (): void {
    // A pending second-factor session is not a signed-in one. `ots.central` has
    // refused it since task T7 and the issue leg reads the identity from the
    // guard, which holds nobody yet.
    $tenant = t10MfaTenant();
    $identity = $this->totpPendingIdentity();

    $membership = $this->handoffMembership($identity, $tenant);

    expect($this->handoffStart($membership))->toBeNull()
        ->and(HandoffToken::query()->count())->toBe(0);
});

it('reads nothing from the tenant database for a stranger on an ots.can route', function (): void {
    // The refusal comes **before** the question: `RequirePermission` answers the
    // neutral page with no identity, so no grant row is read and the tenant
    // connection is never touched. A practice user without MFA has no identity
    // here, which is the whole point.
    $tenant = t10MfaTenant();

    Tenant::forgetCurrent();

    $queries = t10MfaTenantQueries(function () use ($tenant): void {
        $this->get('http://'.$tenant->subdomain.'.ots.test/t10mfa/rows')->assertNotFound();
    });

    expect($queries)->toBe(0);
});

it('refuses a practice route for a stranger even though the practice is real', function (): void {
    $tenant = t10MfaTenant();

    Tenant::forgetCurrent();

    $this->get('http://'.$tenant->subdomain.'.ots.test/t10mfa/inside')->assertNotFound();
});

it('refuses the exchange when the factor is reset between the legs', function (): void {
    // The case that actually bites: the token was minted while the account held
    // a factor, and the factor was taken away before it was spent. The
    // credential version is what reaches back across that gap.
    $tenant = t10MfaTenant();

    [$identity] = $this->totpSignedIn();

    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    expect($token)->not->toBeNull();

    $this->staleByReset((int) $identity->getKey());

    expect($this->handoffEnter($tenant, $token)['entered'])->toBeFalse()
        // Nothing was signed in on the practice host, and the token was not
        // spent either: the admission runs before the spend.
        ->and($this->handoffRows((int) $identity->getKey())[0]->used_at)->toBeNull();

    // The follow-up request is deliberately not asserted here. In this suite the
    // central and practice sessions are one attribute bag, so the browser still
    // carries the central guard and an `ots.can` route answers the honest 403
    // rather than the neutral page a real browser with no practice cookie would
    // get. What the exchange did — refuse, and spend nothing — is the thing this
    // test is about, and it is asserted above.
});

it('refuses the exchange when the last factor is deleted and the version moves with it', function (): void {
    // `ots:reset-identity-factors` deletes the factors **and** raises the
    // version, which is why the admission check does not re-read the factor
    // tables at the exchange. Here both halves happen, which is the shape the
    // command ships.
    $tenant = t10MfaTenant();

    [$identity] = $this->totpSignedIn();

    $membership = $this->handoffMembership($identity, $tenant);

    $token = $this->handoffToken($membership, $tenant);

    TotpFactor::query()->where('identity_id', $identity->getKey())->delete();
    $this->staleByReset((int) $identity->getKey());

    expect($this->handoffEnter($tenant, $token)['entered'])->toBeFalse();
});

it('reaches tenant data once the handoff has run, and only through the permission', function (): void {
    // The honest path. The membership resolves centrally, the role assignment
    // resolves in the tenant database, and the two agree — which is the thing
    // the handoff had to produce.
    $tenant = t10MfaTenant();

    [$identity] = $this->totpSignedIn();

    $membership = $this->handoffMembership($identity, $tenant);

    $tenant->makeCurrent();
    TenantRoleRowsInTests::assign(
        Role::query()->where('name', BuiltInRoles::DOCTOR)->firstOrFail(),
        (int) $identity->getKey(),
    );

    $token = $this->handoffToken($membership, $tenant);

    expect($this->handoffEnter($tenant, $token)['entered'])->toBeTrue();

    $host = 'http://'.$tenant->subdomain.'.ots.test';

    $this->get($host.'/t10mfa/inside')->assertOk();
    $this->get($host.'/t10mfa/rows')->assertOk()->assertSee('rows:3');
});

it('refuses a permission the role does not hold, honestly and not with the neutral page', function (): void {
    // The one refusal `RequirePermission` answers honestly: the requester is
    // signed in and belongs to this practice, so "not found" would send a
    // colleague to the wrong question. It also proves the handoff did not hand
    // out a permission along with the session.
    $tenant = t10MfaTenant();

    [$identity] = $this->totpSignedIn();

    $membership = $this->handoffMembership($identity, $tenant);

    $tenant->makeCurrent();
    TenantRoleRowsInTests::assign(
        Role::query()->where('name', BuiltInRoles::DOCTOR)->firstOrFail(),
        (int) $identity->getKey(),
    );

    Route::middleware(RequirePermission::ALIAS.':core.roles.manage')
        ->get('/t10mfa/manage', static fn (): string => 'manage');

    $token = $this->handoffToken($membership, $tenant);

    expect($this->handoffEnter($tenant, $token)['entered'])->toBeTrue();

    $this->get('http://'.$tenant->subdomain.'.ots.test/t10mfa/manage')->assertForbidden();
});

it('refuses tenant data to somebody who entered a different practice', function (): void {
    // Two real practices. A session established on one must not read the
    // other's rows.
    //
    // The two refusals below are different on purpose, and the difference is
    // what `PracticeRoute` and `RequirePermission` each promise. The bare
    // practice declaration answers the **neutral page**, because no membership
    // of that practice exists and a stranger must not learn that the subdomain
    // is one. The `ots.can` route answers the honest **403**, because somebody
    // is signed in and `AccessDenied` is the one refusal OTS gives in words.
    //
    // In production the second request carries no cookie at all — a session is
    // host-only — so a real browser gets the neutral page there too. The 403
    // here is the shared-session artefact this suite has; what it still proves
    // is that no row of the other practice came back.
    $first = t10MfaTenant('handoverone');
    $second = t10MfaTenant('handovertwo');

    [$identity] = $this->totpSignedIn();

    $membership = $this->handoffMembership($identity, $first);

    $first->makeCurrent();
    TenantRoleRowsInTests::assign(
        Role::query()->where('name', BuiltInRoles::DOCTOR)->firstOrFail(),
        (int) $identity->getKey(),
    );

    $token = $this->handoffToken($membership, $first);

    expect($this->handoffEnter($first, $token)['entered'])->toBeTrue();

    $this->get('http://handoverone.ots.test/t10mfa/rows')->assertOk();

    Tenant::forgetCurrent();

    $this->get('http://handovertwo.ots.test/t10mfa/inside')->assertNotFound();

    $this->get('http://handovertwo.ots.test/t10mfa/rows')
        ->assertForbidden()
        ->assertDontSee('rows:');
});
