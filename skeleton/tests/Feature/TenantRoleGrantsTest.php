<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use OpenTibbStack\Core\Access\RoleGrants;
use OpenTibbStack\Core\Contracts\PermissionRegistry;
use OpenTibbStack\Core\Exceptions\UnknownPermission;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Models\Tenant\Role;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use Tests\Fixtures\Permissions\ExampleModulePermissions;
use Tests\Support\CreatesTenantsForReal;
use Tests\Support\RefreshesLandlordDatabase;
use Tests\Support\TenantRoleRowsInTests;

/*
 * Reading a role's grants out of a real tenant database (Phase 2 deliverable 6,
 * decision 0018, task T4).
 *
 * `RoleGrantsTest` in the core package proves what the filter decides, with no
 * database. This file proves the half that needs one: that the read goes to the
 * current tenant's own grant rows through the model's own connection, that a
 * dead grant is dropped from the answer and left in the table, and that the
 * registry is read without being sealed any earlier than it already is.
 */

uses(RefreshesLandlordDatabase::class, CreatesTenantsForReal::class);

beforeEach(function (): void {
    $this->prepareRealTenantCreation();
});

afterEach(function (): void {
    $this->cleanUpRealTenants();
});

function roleGrantsTenant(string $subdomain = 'rolegrants'): Tenant
{
    $tenant = app(CreateTenant::class)->create('Role Grants Practice', $subdomain);

    $tenant->makeCurrent();

    return $tenant;
}

it('returns the grants this role holds, in one order, through the role\'s own connection', function (): void {
    roleGrantsTenant();

    $role = TenantRoleRowsInTests::role('grants-reader');
    $other = TenantRoleRowsInTests::role('grants-bystander');

    TenantRoleRowsInTests::grant($role, 'core.roles.manage');
    TenantRoleRowsInTests::grant($role, 'core.memberships.view');
    TenantRoleRowsInTests::grant($other, 'core.roles.view');

    // Sorted by the database, so a caller, a screen and a test all see one
    // order. A role reads its own grants and no other role's.
    expect($role->grantedPermissionNames())->toBe(['core.memberships.view', 'core.roles.manage'])
        ->and($other->grantedPermissionNames())->toBe(['core.roles.view']);
});

it('holds nothing until something grants something', function (): void {
    roleGrantsTenant();

    // The state every role in every tenant is in today: task T4 ships no writer,
    // seeding is task T5, and a role that holds nothing denies everybody — the
    // correct state for a schema that ships before its roles.
    expect(TenantRoleRowsInTests::role('grants-empty')->grantedPermissionNames())->toBe([]);
});

it('drops a grant the installed code no longer offers, and leaves the row alone', function (): void {
    roleGrantsTenant();

    $role = TenantRoleRowsInTests::role('grants-dead');

    TenantRoleRowsInTests::grant($role, 'core.roles.view');
    TenantRoleRowsInTests::grant($role, 'module.gone.away');

    // Fail closed: the unknown name is not returned, so the gate denies it.
    expect($role->grantedPermissionNames())->toBe(['core.roles.view']);

    // And the row stays. Deleting it on a read path would make a temporarily
    // disabled module lose its grants permanently, so an operator decides
    // instead — which is what the reported warning is for.
    expect(TenantRoleRowsInTests::storedGrants($role))->toBe(['core.roles.view', 'module.gone.away']);
});

it('reports a dead grant once per process, not once per read', function (): void {
    roleGrantsTenant();

    $role = TenantRoleRowsInTests::role('grants-reported');
    TenantRoleRowsInTests::grant($role, 'module.gone.away');

    $logged = [];

    Log::listen(static function (object $message) use (&$logged): void {
        /** @var object{level: string, message: string, context: array<string, mixed>} $message */
        $logged[] = [$message->level, $message->message, $message->context];
    });

    // Three reads of the same dead grant, through the container's one
    // `RoleGrants` — which is what makes once-per-instance and once-per-process
    // the same statement.
    $role->grantedPermissionNames();
    $role->grantedPermissionNames();
    $role->fresh()?->grantedPermissionNames();

    expect($logged)->toHaveCount(1)
        ->and($logged[0][0])->toBe('warning')
        ->and($logged[0][2])->toBe([
            'role_id' => $role->getKey(),
            'permission' => 'module.gone.away',
        ]);
});

it('refuses a permission name no writer may store', function (): void {
    roleGrantsTenant();

    $grants = app(RoleGrants::class);

    // The check every writer of a grant row owes, in the transaction that writes
    // it. Task T4 ships no writer, so this is the specification task T5
    // implements; the refusal carries the name sanitised and no role and no
    // tenant.
    expect(fn () => $grants->assertRegistered('core.roles.invent'))->toThrow(UnknownPermission::class)
        ->and(fn () => $grants->assertRegistered('NOT A PERMISSION'))->toThrow(UnknownPermission::class);

    $grants->assertRegistered('core.roles.view');
});

it('does not seal the permission registry by being resolved', function (): void {
    // The registry seals itself on its first read, so that a module cannot
    // register permissions after a gate has already answered (task T3).
    // Resolving `RoleGrants` must therefore not read it: if it did, every
    // request that touched a role would close the registry earlier than the
    // application intends, and a module service provider that registers during
    // boot would start throwing.
    $registry = app(PermissionRegistry::class);

    app(RoleGrants::class);

    $registry->register(new ExampleModulePermissions);

    expect($registry->has('example-module.widgets.view'))->toBeTrue();
});
