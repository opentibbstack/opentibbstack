<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use OpenTibbStack\Core\Access\BuiltInRoles;
use OpenTibbStack\Core\Access\CentralRoute;
use OpenTibbStack\Core\Access\RequirePermission;
use OpenTibbStack\Core\Access\TenantPermissions;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Models\Landlord\Identity;
use OpenTibbStack\Core\Models\Landlord\IdentityTenant;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Models\Tenant\Role;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use Tests\Support\CleansLandlordRows;
use Tests\Support\CreatesTenantsForReal;
use Tests\Support\StampsSessions;
use Tests\Support\TenantRoleRowsInTests;

/*
 * The gate: what one person may do inside one practice (Phase 2 deliverables 6
 * and 10, decisions 0004 and 0018, task T7).
 *
 * The first code in OTS that reads a grant row to permit or refuse anything.
 * Until this task a permission existed, a built-in role held it, and nothing
 * asked.
 *
 * One real tenant, created through `ots:create-tenant`, so the roles under test
 * are the three built-in ones task T5 seeds and their six grant rows — not rows
 * this file invented. The identity and its membership are landlord rows, because
 * decision 0004 splits identity from access and the resolver has to cross that
 * split in the right order.
 *
 * Nothing can sign in until task T9, so every request here authenticates without
 * going through the sign-in flow. What is proved is the gate, not the sign-in:
 * the real refusals at the login screen and the handoff exchange belong to that
 * task and are proved there.
 *
 * From task T17 that is `signedInWithStamps()` rather than a bare `actingAs()`.
 * A signed-in session now carries three stamps, and
 * `Identity\EnforceSessionLifetime` ends one that has none — so a bare
 * `actingAs()` would be a session the platform refuses, and every assertion below
 * would be about the session gate instead of about the permission gate. The gate
 * is not switched off for these tests and an unstamped session is not excused
 * under the runner: the fixture does what a sign-in does
 * (`Tests\Support\StampsSessions`).
 */

uses(CleansLandlordRows::class, CreatesTenantsForReal::class, StampsSessions::class);

beforeEach(function (): void {
    $this->prepareRealTenantCreation();

    $GLOBALS['ots_t7_gate_reached'] = false;

    // One probe per permission, plus a central one. Registered before the tenant
    // exists, because a route table is built once per request and these never
    // read it.
    Route::middleware(RequirePermission::ALIAS.':core.memberships.view')
        ->get('/t7/memberships', static function (): string {
            $GLOBALS['ots_t7_gate_reached'] = true;

            return 'memberships';
        });

    Route::middleware(RequirePermission::ALIAS.':core.roles.manage')
        ->get('/t7/roles', static function (): string {
            $GLOBALS['ots_t7_gate_reached'] = true;

            return 'roles';
        });

    Route::middleware(CentralRoute::ALIAS)->get('/t7/picker', static function (): string {
        $GLOBALS['ots_t7_gate_reached'] = true;

        return 'picker';
    });
});

afterEach(function (): void {
    $this->cleanUpRealTenants();
});

/**
 * One real practice, created the way an operator creates one, and made current.
 */
function p2t7Tenant(string $subdomain = 'gatehouse'): Tenant
{
    $tenant = app(CreateTenant::class)->create('Gate Practice '.$subdomain, $subdomain);

    $tenant->makeCurrent();

    return $tenant;
}

/**
 * One identity row, inserted directly: this file needs a person to be, not a
 * person to be created, and task T2a's writer has its own tests.
 */
function p2t7Identity(string $email = 'gate@example.test'): Identity
{
    $id = (int) DB::connection(LandlordMigrations::CONNECTION)->table(Identity::TABLE)->insertGetId([
        'email' => $email,
        'password' => null,
        'account_type' => AccountType::PracticeUser->value,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    /** @var Identity $identity */
    $identity = Identity::query()->findOrFail($id);

    return $identity;
}

function p2t7Membership(Identity $identity, Tenant $tenant): void
{
    DB::connection(LandlordMigrations::CONNECTION)->table(IdentityTenant::TABLE)->insert([
        'identity_id' => $identity->getKey(),
        'tenant_id' => $tenant->getKey(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * The built-in role of this name, in the current tenant.
 */
function p2t7Role(string $name): Role
{
    /** @var Role $role */
    $role = Role::query()->where('name', $name)->firstOrFail();

    return $role;
}

function p2t7Resolver(): TenantPermissions
{
    return app(TenantPermissions::class);
}

function p2t7GateReached(): bool
{
    return $GLOBALS['ots_t7_gate_reached'] === true;
}

it('resolves the grants a built-in role holds, and no others', function (): void {
    $tenant = p2t7Tenant();
    $identity = p2t7Identity();

    p2t7Membership($identity, $tenant);
    TenantRoleRowsInTests::assign(p2t7Role(BuiltInRoles::DOCTOR), (int) $identity->getKey());

    // Exactly what task T5 seeded for Doctor: seeing who works in this practice,
    // and nothing else.
    expect(p2t7Resolver()->granted((int) $identity->getKey(), $tenant->getKey()))
        ->toBe(['core.memberships.view']);
});

it('adds the grants of every role one person holds', function (): void {
    $tenant = p2t7Tenant();
    $identity = p2t7Identity();

    p2t7Membership($identity, $tenant);
    TenantRoleRowsInTests::assign(p2t7Role(BuiltInRoles::DOCTOR), (int) $identity->getKey());
    TenantRoleRowsInTests::assign(p2t7Role(BuiltInRoles::TENANT_ADMIN), (int) $identity->getKey());

    // Roles are additive and the union is deduplicated: both roles hold
    // core.memberships.view, and it appears once.
    expect(p2t7Resolver()->granted((int) $identity->getKey(), $tenant->getKey()))->toBe([
        'core.memberships.manage',
        'core.memberships.view',
        'core.roles.manage',
        'core.roles.view',
    ]);
});

it('grants nothing to an assignment whose identity holds no membership', function (): void {
    $tenant = p2t7Tenant();
    $identity = p2t7Identity();

    // The row the database cannot refuse: role_assignments.identity_id crosses a
    // database boundary and can have no foreign key, so a tenant database may
    // hold an assignment for somebody who never belonged to this practice. The
    // central membership is asked first, and the answer is nothing.
    TenantRoleRowsInTests::assign(p2t7Role(BuiltInRoles::TENANT_ADMIN), (int) $identity->getKey());

    expect(p2t7Resolver()->granted((int) $identity->getKey(), $tenant->getKey()))->toBe([])
        ->and(p2t7Resolver()->allows((int) $identity->getKey(), $tenant->getKey(), 'core.roles.manage'))
        ->toBeFalse();
});

it('grants nothing for an identity id that names nobody', function (): void {
    $tenant = p2t7Tenant();

    TenantRoleRowsInTests::assign(p2t7Role(BuiltInRoles::TENANT_ADMIN), 987654);

    expect(p2t7Resolver()->granted(987654, $tenant->getKey()))->toBe([]);
});

it('grants nothing to a membership with no role', function (): void {
    $tenant = p2t7Tenant();
    $identity = p2t7Identity();

    // Belonging to a practice is not access to anything in it. Deliverable 11's
    // per-tenant suspension will make a membership mean less; it never makes one
    // mean more.
    p2t7Membership($identity, $tenant);

    expect(p2t7Resolver()->granted((int) $identity->getKey(), $tenant->getKey()))->toBe([]);
});

it('reads the rows once per person and practice', function (): void {
    $tenant = p2t7Tenant();
    $identity = p2t7Identity();

    p2t7Membership($identity, $tenant);
    TenantRoleRowsInTests::assign(p2t7Role(BuiltInRoles::DOCTOR), (int) $identity->getKey());

    $resolver = p2t7Resolver();
    $resolver->granted((int) $identity->getKey(), $tenant->getKey());

    $queries = 0;

    DB::listen(static function () use (&$queries): void {
        $queries++;
    });

    expect($resolver->allows((int) $identity->getKey(), $tenant->getKey(), 'core.memberships.view'))->toBeTrue()
        ->and($resolver->allows((int) $identity->getKey(), $tenant->getKey(), 'core.roles.manage'))->toBeFalse()
        ->and($queries)->toBe(0);
});

it('does not answer one practice from another practice\'s memo', function (): void {
    // The memo is keyed by tenant and identity, never by identity alone: a
    // worker serves more than one practice in one process.
    $tenantA = p2t7Tenant('gate-a');
    $identity = p2t7Identity();

    p2t7Membership($identity, $tenantA);
    TenantRoleRowsInTests::assign(p2t7Role(BuiltInRoles::TENANT_ADMIN), (int) $identity->getKey());

    $resolver = p2t7Resolver();

    expect($resolver->allows((int) $identity->getKey(), $tenantA->getKey(), 'core.roles.manage'))->toBeTrue();

    $tenantB = p2t7Tenant('gate-b');

    // Same person, same process, no membership of B and no role there.
    expect($resolver->granted((int) $identity->getKey(), $tenantB->getKey()))->toBe([]);
});

it('answers an ability check from the tenant\'s own rows', function (): void {
    $tenant = p2t7Tenant();
    $identity = p2t7Identity();

    p2t7Membership($identity, $tenant);
    TenantRoleRowsInTests::assign(p2t7Role(BuiltInRoles::DOCTOR), (int) $identity->getKey());

    // One hook, so a Blade @can, a controller authorize() and the route
    // declaration cannot drift apart.
    //
    // Asked through the Gate rather than through $identity->can(): the published
    // Identity model does not use Laravel's Authorizable trait, and adding it
    // would change a published model's surface, which needs a proposal
    // (AGENTS.md section 10). @can, authorize() and Gate::allows() all reach the
    // same hook without it.
    expect(Gate::forUser($identity)->allows('core.memberships.view'))->toBeTrue()
        ->and(Gate::forUser($identity)->allows('core.roles.manage'))->toBeFalse()
        // A name the registry does not offer falls through to Laravel's own
        // ability list, which core defines nothing in, so it denies.
        ->and(Gate::forUser($identity)->allows('core.audit.view'))->toBeFalse();

    $this->signedInWithStamps($identity);

    expect(Gate::allows('core.memberships.view'))->toBeTrue()
        ->and(Gate::allows('core.roles.manage'))->toBeFalse();
});

it('leaves an ability an application defines for itself alone', function (): void {
    $tenant = p2t7Tenant();
    $identity = p2t7Identity();

    p2t7Membership($identity, $tenant);

    // The hook returns true or falls through, never false, so it cannot veto an
    // ability that has nothing to do with OTS permissions.
    Gate::define('something-of-my-own', static fn (): bool => true);

    expect(Gate::forUser($identity)->allows('something-of-my-own'))->toBeTrue();
});

it('serves a route whose permission the signed-in person holds', function (): void {
    $tenant = p2t7Tenant();
    $identity = p2t7Identity();

    p2t7Membership($identity, $tenant);
    TenantRoleRowsInTests::assign(p2t7Role(BuiltInRoles::DOCTOR), (int) $identity->getKey());

    $this->signedInWithStamps($identity)
        ->get('http://'.$tenant->subdomain.'.ots.test/t7/memberships')
        ->assertOk()
        ->assertSee('memberships');

    expect(p2t7GateReached())->toBeTrue();
});

it('refuses with 403 when the signed-in person lacks the permission', function (): void {
    $tenant = p2t7Tenant();
    $identity = p2t7Identity();

    p2t7Membership($identity, $tenant);
    TenantRoleRowsInTests::assign(p2t7Role(BuiltInRoles::DOCTOR), (int) $identity->getKey());

    // The one access refusal that is not the neutral page: this requester is
    // signed in and belongs to this practice. The body names no permission and
    // no role.
    $response = $this->signedInWithStamps($identity)
        ->get('http://'.$tenant->subdomain.'.ots.test/t7/roles');

    $response->assertForbidden()
        ->assertSee('No access')
        ->assertSee('You do not have access to this page.')
        ->assertDontSee('core.roles.manage')
        ->assertDontSee(BuiltInRoles::DOCTOR);

    expect(p2t7GateReached())->toBeFalse();
});

it('refuses with 403 as JSON under the api prefix', function (): void {
    $tenant = p2t7Tenant();
    $identity = p2t7Identity();

    p2t7Membership($identity, $tenant);

    Route::middleware(RequirePermission::ALIAS.':core.roles.manage')
        ->get('/api/t7/roles', static fn (): array => ['roles' => true]);

    $this->signedInWithStamps($identity)
        ->getJson('http://'.$tenant->subdomain.'.ots.test/api/t7/roles')
        ->assertForbidden()
        ->assertExactJson(['message' => 'You do not have access to this page.']);
});

it('refuses with the neutral page when nobody is signed in', function (): void {
    $tenant = p2t7Tenant();

    // No identity: an anonymous probe learns nothing, not even that the address
    // exists. Task T9 turns this into a redirect to the sign-in screen.
    $this->get('http://'.$tenant->subdomain.'.ots.test/t7/memberships')
        ->assertNotFound()
        ->assertSee('This address does not exist', escape: false);

    expect(p2t7GateReached())->toBeFalse();
});

it('refuses with the neutral page when no practice is current, reading nothing', function (): void {
    $identity = p2t7Identity();

    // Signed in **before** the listener, because the fixture reads the identity
    // row to stamp the session with the credential version it holds, and that read
    // is not what this test counts. What it counts is the requests's own queries.
    $this->signedInWithStamps($identity);

    $queries = 0;

    DB::listen(static function () use (&$queries): void {
        $queries++;
    });

    // The central host holds no tenant. A tenant permission has no meaning
    // there, and the refusal comes before the question: nothing is read on any
    // connection, so no tenant model falls back to whatever connection happens
    // to be configured. The session gate reads no row either: `actingAs()`
    // memoises the account, so `$request->user()` answers from memory — which is
    // what a real request gets too, from the one lookup the guard makes.
    $this->get('http://ots.test/t7/memberships')->assertNotFound();

    expect(p2t7GateReached())->toBeFalse()
        ->and($queries)->toBe(0);
});

it('serves a central route to a signed-in person on the central host', function (): void {
    $identity = p2t7Identity();

    $this->signedInWithStamps($identity)->get('http://ots.test/t7/picker')->assertOk()->assertSee('picker');

    expect(p2t7GateReached())->toBeTrue();
});

it('refuses a central route reached inside a practice', function (): void {
    $tenant = p2t7Tenant();
    $identity = p2t7Identity();

    p2t7Membership($identity, $tenant);

    // The mirror of RequireTenant: a central screen on a practice's own address
    // is refused. The tenant picker lists every practice a person belongs to, and
    // it does not answer from behind one practice's hostname.
    $this->signedInWithStamps($identity)
        ->get('http://'.$tenant->subdomain.'.ots.test/t7/picker')
        ->assertNotFound();

    expect(p2t7GateReached())->toBeFalse();
});

it('sends a central route with no identity to the sign-in screen', function (): void {
    // Task T7 answered this with the neutral page and said why: "there is no
    // sign-in route to redirect to until task T9". Task T9 built it, so the
    // refusal is now the redirect it was always meant to be. The handler is
    // still never entered, which is what "refused" means.
    $this->get('http://ots.test/t7/picker')->assertRedirect('/sign-in');

    expect(p2t7GateReached())->toBeFalse();
});

it('gives one person different access in two practices', function (): void {
    // MASTERPLAN's first Phase 2 acceptance check — "One user holds different
    // roles in two tenants and sees only what each role allows" — for the
    // resolver half, and AGENTS.md rule 9 for this feature: the grants of
    // practice A are never visible inside practice B.
    $tenantA = p2t7Tenant('gate-iso-a');
    $identity = p2t7Identity();

    p2t7Membership($identity, $tenantA);
    TenantRoleRowsInTests::assign(p2t7Role(BuiltInRoles::TENANT_ADMIN), (int) $identity->getKey());

    $tenantB = p2t7Tenant('gate-iso-b');

    p2t7Membership($identity, $tenantB);
    TenantRoleRowsInTests::assign(p2t7Role(BuiltInRoles::DOCTOR), (int) $identity->getKey());

    $resolver = p2t7Resolver();

    // Resolved inside B, which is current: the Doctor set and nothing of A's.
    expect($resolver->granted((int) $identity->getKey(), $tenantB->getKey()))
        ->toBe(['core.memberships.view']);

    $tenantA->makeCurrent();

    expect($resolver->granted((int) $identity->getKey(), $tenantA->getKey()))->toBe([
        'core.memberships.manage',
        'core.memberships.view',
        'core.roles.manage',
        'core.roles.view',
    ]);

    // And over a request, which is the way a screen will ask: the same person,
    // signed in, is refused in B what A lets them do.
    $this->signedInWithStamps($identity)
        ->get('http://'.$tenantA->subdomain.'.ots.test/t7/roles')
        ->assertOk();

    $this->signedInWithStamps($identity)
        ->get('http://'.$tenantB->subdomain.'.ots.test/t7/roles')
        ->assertForbidden();
});

it('denies a grant the installed code no longer offers', function (): void {
    $tenant = p2t7Tenant();
    $identity = p2t7Identity();

    p2t7Membership($identity, $tenant);

    // A row written by hand, or left behind by an uninstalled module. RoleGrants
    // drops it on the read, so it never reaches the resolver's answer and the
    // gate denies: an unknown grant resolved optimistically would be a wildcard.
    $role = TenantRoleRowsInTests::role('gate-dead-grant');

    TenantRoleRowsInTests::grant($role, 'module.gone.away');
    TenantRoleRowsInTests::assign($role, (int) $identity->getKey());

    expect(p2t7Resolver()->granted((int) $identity->getKey(), $tenant->getKey()))->toBe([])
        ->and(TenantRoleRowsInTests::storedGrants($role))->toBe(['module.gone.away']);
});
