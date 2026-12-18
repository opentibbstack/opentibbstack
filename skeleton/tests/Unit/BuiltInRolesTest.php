<?php

declare(strict_types=1);

use OpenTibbStack\Core\Access\BuiltInRoles;
use OpenTibbStack\Core\Access\CorePermissions;
use OpenTibbStack\Core\Contracts\Permission;

/*
 * The three built-in roles and what each one holds (MASTERPLAN Phase 2
 * deliverable 7, decision 0004, task T5).
 *
 * An exact-list pin, the shape `CorePermissionsTest` uses: a fourth role or a
 * fifth grant has to be a reviewed diff here rather than something noticed
 * later in a practice's database. No database, no tenant and no application —
 * which roles core ships is a fact about the code.
 */

it('ships exactly three built-in roles, with exactly these grants', function (): void {
    expect(BuiltInRoles::definitions())->toBe([
        'Tenant Admin' => [
            'core.roles.view',
            'core.roles.manage',
            'core.memberships.view',
            'core.memberships.manage',
        ],
        'Doctor' => [
            'core.memberships.view',
        ],
        'Staff' => [
            'core.memberships.view',
        ],
    ]);
});

it('names the three roles decision 0004 names', function (): void {
    // The constants are the handle a seeded row is found by: `roles.name` is
    // unique and a built-in role cannot be renamed in Phase 2, which is why
    // there is no slug column.
    expect(BuiltInRoles::names())->toBe([
        BuiltInRoles::TENANT_ADMIN,
        BuiltInRoles::DOCTOR,
        BuiltInRoles::STAFF,
    ])
        ->and([BuiltInRoles::TENANT_ADMIN, BuiltInRoles::DOCTOR, BuiltInRoles::STAFF])
        ->toBe(['Tenant Admin', 'Doctor', 'Staff']);
});

it('grants only permissions the installed code offers', function (): void {
    // The registry is the vocabulary (decision 0018): a name here that core does
    // not declare would be refused by RoleGrants::assertRegistered() at seeding
    // time, which fails a tenant creation. Caught here instead, with no database
    // in the way.
    $offered = array_map(
        static fn (Permission $permission): string => $permission->name,
        (new CorePermissions)->permissions(),
    );

    $granted = array_unique(array_merge(...array_values(BuiltInRoles::definitions())));

    sort($granted);
    sort($offered);

    expect(array_values(array_diff($granted, $offered)))->toBe([]);
});

it('gives the admin role every permission and the clinical roles only the member list', function (): void {
    $definitions = BuiltInRoles::definitions();

    $offered = array_map(
        static fn (Permission $permission): string => $permission->name,
        (new CorePermissions)->permissions(),
    );

    sort($offered);

    $admin = $definitions[BuiltInRoles::TENANT_ADMIN];
    sort($admin);

    // Stated as a property rather than as a second copy of the list: the admin
    // role is the one that runs a practice's own access, and neither clinical
    // role may change access — deny by default only means something if reading
    // and changing are separately grantable.
    expect($admin)->toBe($offered)
        ->and($definitions[BuiltInRoles::DOCTOR])->toBe(['core.memberships.view'])
        ->and($definitions[BuiltInRoles::STAFF])->toBe(['core.memberships.view'])
        ->and($definitions[BuiltInRoles::DOCTOR])->not->toContain('core.memberships.manage')
        ->and($definitions[BuiltInRoles::STAFF])->not->toContain('core.roles.view');
});
