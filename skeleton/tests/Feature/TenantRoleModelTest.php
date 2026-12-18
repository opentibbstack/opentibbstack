<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\MassAssignmentException;
use OpenTibbStack\Core\Exceptions\TenantDatabaseUnusable;
use OpenTibbStack\Core\Models\Tenant\Role;
use OpenTibbStack\Core\Models\Tenant\RoleAssignment;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use Tests\Support\CreatesTenantsForReal;
use Tests\Support\RefreshesLandlordDatabase;
use Tests\Support\TenantRoleRowsInTests;

/*
 * The two published tenant models (Phase 2 deliverable 6, decisions 0004, 0014
 * and 0018, task T4).
 *
 * Most of this file needs no tenant at all: which connection a model is bound
 * to, what it calls its table, what is mass assignable and what relations it
 * publishes are properties of the class. Only the last two tests build a real
 * tenant, which is the economy this file can make.
 */

uses(RefreshesLandlordDatabase::class, CreatesTenantsForReal::class);

afterEach(function (): void {
    $this->cleanUpRealTenants();
});

it('binds both models to the tenant connection and nowhere else', function (string $model): void {
    // AGENTS.md rules 5 and 6: tenant data is read and written only through the
    // current tenant's connection, and the connection is never named by hand.
    // `UsesTenantConnection` takes the name from the multitenancy configuration,
    // so a model cannot drift onto the default connection or the landlord one.
    expect((new $model)->getConnectionName())->toBe(TenantConnection::NAME);
})->with([Role::class, RoleAssignment::class]);

it('names its table from its own constant', function (): void {
    expect((new Role)->getTable())->toBe(Role::TABLE)
        ->and(Role::TABLE)->toBe('roles')
        ->and((new RoleAssignment)->getTable())->toBe(RoleAssignment::TABLE)
        ->and(RoleAssignment::TABLE)->toBe('role_assignments')
        // The grants have no model, so the role names their table: it is the
        // role they belong to, and `RoleGrants` is the door onto them.
        ->and(Role::TABLE_PERMISSIONS)->toBe('role_permissions');
});

it('makes nothing mass assignable', function (string $model): void {
    // `['*']` guards every attribute, including one a later migration adds, so a
    // new column is closed by default rather than open until somebody remembers
    // to list it (AGENTS.md rule 17). Totally guarded also means fill() refuses
    // rather than silently discarding, which is what this asserts.
    expect((new $model)->getGuarded())->toBe(['*'])
        ->and(fn () => (new $model)->fill(['name' => 'from-input', 'identity_id' => 1]))
        ->toThrow(MassAssignmentException::class);
})->with([Role::class, RoleAssignment::class]);

it('reads built_in back as a boolean', function (): void {
    expect((new Role)->getCasts()['built_in'] ?? null)->toBe('boolean');
});

it('publishes no relation from a tenant model to a landlord model', function (): void {
    // `RoleAssignment` carries the central identity's id and no relation to
    // `Identity`: one class never references a landlord model and a tenant model
    // (AGENTS.md rule 6, decision 0014 section 5), and the two rows live in two
    // databases reached by two MySQL accounts, so Eloquent could not load it
    // anyway.
    expect(method_exists(RoleAssignment::class, 'identity'))->toBeFalse()
        ->and(method_exists(RoleAssignment::class, 'role'))->toBeTrue()
        ->and(method_exists(Role::class, 'assignments'))->toBeTrue();
});

it('relates a role to its assignments inside one tenant', function (): void {
    $this->prepareRealTenantCreation();

    $tenant = app(CreateTenant::class)->create('Role Model Practice', 'rolemodel');
    $tenant->makeCurrent();

    $role = TenantRoleRowsInTests::role('model-related');
    TenantRoleRowsInTests::assign($role, 4242);

    $assignment = RoleAssignment::query()->firstOrFail();

    expect($role->assignments()->count())->toBe(1)
        ->and($assignment->identity_id)->toBe(4242)
        ->and($assignment->role()->firstOrFail()->getKey())->toBe($role->getKey())
        ->and($role->refresh()->built_in)->toBeFalse();
});

it('refuses to read a role with no tenant current', function (): void {
    // The tenant connection carries no database and no credentials until a
    // tenant is made current, and the resolver throws rather than falling back
    // to the landlord connection (task T5b). A published model inherits that:
    // there is no "default tenant" and no silent read of the wrong database.
    expect(fn () => Role::query()->count())->toThrow(TenantDatabaseUnusable::class);
});
