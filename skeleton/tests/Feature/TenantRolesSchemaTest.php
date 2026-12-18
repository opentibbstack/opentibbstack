<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Contracts\Permission;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Models\Tenant\Role;
use OpenTibbStack\Core\Models\Tenant\RoleAssignment;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use Tests\Support\CreatesTenantsForReal;
use Tests\Support\RefreshesLandlordDatabase;
use Tests\Support\TenantRoleRowsInTests;

/*
 * The shape of the three tenant role tables, inside a real tenant database
 * (Phase 2 deliverable 6, decisions 0004 and 0018, task T4).
 *
 * The assertions here are about the schema, not the models: a constraint the
 * database enforces holds for a hand-written row, a seeder and a future
 * procedural page, and a constraint only a model enforces does not. The same
 * split `TenantsTableTest` makes for the landlord side.
 *
 * ## Why a real tenant, and why the tests are few and dense
 *
 * These tables exist only inside a tenant database, and they are put there by
 * the first tenant migration this repository has ever had — run by
 * `CreateTenant` through `TenantMigrations`, inside a tenant that is still
 * `suspended`, through the write gate's schema maintenance window. Asserting the
 * shape anywhere else would assert a copy of it.
 *
 * One tenant per test is forced by the harness rather than chosen: the landlord
 * database is refreshed at every setUp, so no tenant row survives a test. The
 * economy is therefore in the number of tests. Where a question has several cases
 * — six columns that must carry a value, two tables that must refuse a missing
 * role — the cases are looped inside one test and the outcome is asserted as a
 * keyed set, which keeps the failure message specific without paying for a tenant
 * per case.
 *
 * Role names here are opaque fixture strings, never a person's name and never a
 * real practice role (AGENTS.md rule 11).
 */

uses(RefreshesLandlordDatabase::class, CreatesTenantsForReal::class);

beforeEach(function (): void {
    $this->prepareRealTenantCreation();
});

afterEach(function (): void {
    $this->cleanUpRealTenants();
});

/**
 * One active tenant, current, with its schema in place.
 */
function rolesSchemaTenant(string $subdomain = 'roleshape'): Tenant
{
    $tenant = app(CreateTenant::class)->create('Role Shape Practice', $subdomain);

    $tenant->makeCurrent();

    return $tenant;
}

/**
 * The columns of one tenant table, as name => type name.
 *
 * @return array<string, string>
 */
function rolesSchemaColumns(string $table): array
{
    return array_column(
        Schema::connection(TenantConnection::NAME)->getColumns($table),
        'type_name',
        'name',
    );
}

/**
 * The nullable columns of one tenant table.
 *
 * @return list<string>
 */
function rolesSchemaNullable(string $table): array
{
    return array_keys(array_filter(array_column(
        Schema::connection(TenantConnection::NAME)->getColumns($table),
        'nullable',
        'name',
    )));
}

/**
 * The indexes of one tenant table, as name => columns.
 *
 * @return array<string, list<string>>
 */
function rolesSchemaIndexes(string $table): array
{
    $indexes = [];

    foreach (Schema::connection(TenantConnection::NAME)->getIndexes($table) as $index) {
        /** @var array{name: string, columns: list<string>} $index */
        $indexes[(string) $index['name']] = $index['columns'];
    }

    ksort($indexes);

    return $indexes;
}

/**
 * One row for each table, complete, as a writer would insert it.
 *
 * @return array<string, array<string, int|string|bool>>
 */
function rolesSchemaRows(int|string|null $roleId = 1): array
{
    return [
        Role::TABLE => ['name' => 'shape-complete-row', 'built_in' => true],
        Role::TABLE_PERMISSIONS => ['role_id' => $roleId, 'permission' => 'core.roles.view'],
        RoleAssignment::TABLE => ['identity_id' => 4242, 'role_id' => $roleId],
    ];
}

it('puts the three role tables, and nothing else, inside the tenant database', function (): void {
    $tenant = rolesSchemaTenant();

    $tables = $this->tablesIn($tenant->database);

    sort($tables);

    // The migrator's own table and the three this task ships. A fourth would
    // mean a migration nobody reviewed ran inside a practice's database.
    // Sorted, so the order here is the alphabet's and not the migrations'.
    expect($tables)->toBe([
        'migrations',
        RoleAssignment::TABLE,
        Role::TABLE_PERMISSIONS,
        Role::TABLE,
    ]);

    expect(rolesSchemaColumns(Role::TABLE))->toBe([
        'id' => 'bigint',
        'name' => 'varchar',
        'built_in' => 'tinyint',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ])
        ->and(rolesSchemaColumns(Role::TABLE_PERMISSIONS))->toBe([
            'id' => 'bigint',
            'role_id' => 'bigint',
            'permission' => 'varchar',
            'created_at' => 'timestamp',
            'updated_at' => 'timestamp',
        ])
        ->and(rolesSchemaColumns(RoleAssignment::TABLE))->toBe([
            'id' => 'bigint',
            'identity_id' => 'bigint',
            'role_id' => 'bigint',
            'created_at' => 'timestamp',
            'updated_at' => 'timestamp',
        ]);

    // Only the timestamps are nullable, in all three tables: every value column
    // must carry a value, and the strict-mode test below proves the database
    // refuses one that does not.
    expect(rolesSchemaNullable(Role::TABLE))->toBe(['created_at', 'updated_at'])
        ->and(rolesSchemaNullable(Role::TABLE_PERMISSIONS))->toBe(['created_at', 'updated_at'])
        ->and(rolesSchemaNullable(RoleAssignment::TABLE))->toBe(['created_at', 'updated_at']);
});

it('indexes exactly what the role tables are queried by, and nothing that reveals a name', function (): void {
    rolesSchemaTenant();

    // One unique key per table on top of the primary key. No index on a role
    // name beyond the unique one, no prefix index anywhere (AGENTS.md rule 13),
    // and no index on `permission` alone: nothing in Phase 2 asks which roles
    // hold a permission, and the phase that ships that screen adds one
    // deliberately.
    expect(rolesSchemaIndexes(Role::TABLE))->toBe([
        'primary' => ['id'],
        'roles_name_unique' => ['name'],
    ])
        ->and(rolesSchemaIndexes(Role::TABLE_PERMISSIONS))->toBe([
            'primary' => ['id'],
            'role_permissions_role_id_permission_unique' => ['role_id', 'permission'],
        ])
        ->and(rolesSchemaIndexes(RoleAssignment::TABLE))->toBe([
            'primary' => ['id'],
            'role_assignments_identity_id_role_id_unique' => ['identity_id', 'role_id'],
            'role_assignments_role_id_foreign' => ['role_id'],
        ]);
});

it('stores a permission name in as many bytes as the grammar allows, and no fewer', function (): void {
    rolesSchemaTenant();

    $column = collect(Schema::connection(TenantConnection::NAME)->getColumns(Role::TABLE_PERMISSIONS))
        ->firstWhere('name', 'permission');

    // The migration writes 120 as a literal, because a migration that calls live
    // code changes meaning when that code changes. This is the test holding the
    // two together, and the ASCII charset is what makes the column's 120
    // characters the same 120 bytes `Permission` counts with strlen().
    expect(Permission::MAX_LENGTH)->toBe(120)
        ->and($column['type'] ?? null)->toBe('varchar(120)');

    $longest = str_repeat('a', Permission::MAX_SEGMENT_LENGTH)
        .'.'.str_repeat('b', Permission::MAX_SEGMENT_LENGTH)
        .'.'.str_repeat('c', Permission::MAX_SEGMENT_LENGTH - 2);

    expect(strlen($longest))->toBe(Permission::MAX_LENGTH);

    $role = TenantRoleRowsInTests::role('shape-longest-grant');

    TenantRoleRowsInTests::grant($role, $longest);

    expect(TenantRoleRowsInTests::storedGrants($role))->toBe([$longest]);
});

it('refuses an insert that omits a value in any column that must carry one', function (): void {
    rolesSchemaTenant();

    $role = TenantRoleRowsInTests::role('shape-missing-values');

    $refused = [];

    // Measured rather than assumed: the tenant connection runs in strict mode, so
    // a NOT NULL column with no default refuses an insert that omits it. This is
    // why no column in this task is a MySQL ENUM — task T2 measured that a NOT
    // NULL ENUM receives an implicit default of its first value, which strict
    // mode then has nothing to refuse, and an omitted column lands as a value
    // nobody wrote.
    foreach ([
        'a role with no name' => [Role::TABLE, 'name'],
        'a role that does not say whether it is built in' => [Role::TABLE, 'built_in'],
        'a grant with no role' => [Role::TABLE_PERMISSIONS, 'role_id'],
        'a grant with no permission' => [Role::TABLE_PERMISSIONS, 'permission'],
        'an assignment with no identity' => [RoleAssignment::TABLE, 'identity_id'],
        'an assignment with no role' => [RoleAssignment::TABLE, 'role_id'],
    ] as $case => [$table, $column]) {
        $row = rolesSchemaRows($role->getKey())[$table];
        unset($row[$column]);

        try {
            DB::connection(TenantConnection::NAME)->table($table)->insert($row);

            $refused[$case] = false;
        } catch (QueryException) {
            $refused[$case] = true;
        }
    }

    expect($refused)->toBe([
        'a role with no name' => true,
        'a role that does not say whether it is built in' => true,
        'a grant with no role' => true,
        'a grant with no permission' => true,
        'an assignment with no identity' => true,
        'an assignment with no role' => true,
    ]);
});

it('refuses a role name that differs only in case, so a built-in name cannot be shadowed', function (): void {
    rolesSchemaTenant();

    TenantRoleRowsInTests::role('shape-doctor', builtIn: true);

    $second = new Role;
    $second->forceFill(['name' => 'Shape-Doctor', 'built_in' => false]);

    // The collation is named in the migration rather than inherited from the
    // environment, so this holds whatever a deployment configures. A
    // case-sensitive index would let a custom role shadow a built-in one by
    // changing one letter's case.
    expect(fn () => $second->save())->toThrow(QueryException::class);
});

it('refuses a duplicate grant and a duplicate assignment', function (): void {
    rolesSchemaTenant();

    $role = TenantRoleRowsInTests::role('shape-duplicates');

    TenantRoleRowsInTests::grant($role, 'core.roles.view');
    TenantRoleRowsInTests::assign($role, 4242);

    // Idempotent seeding and idempotent copy-from-base both rest on these, and
    // on the database rather than on a writer remembering to look first.
    expect(fn () => TenantRoleRowsInTests::grant($role, 'core.roles.view'))
        ->toThrow(QueryException::class)
        ->and(fn () => TenantRoleRowsInTests::assign($role, 4242))
        ->toThrow(QueryException::class);
});

it('refuses a grant and an assignment for a role that does not exist', function (): void {
    rolesSchemaTenant();

    $refused = [];

    foreach ([Role::TABLE_PERMISSIONS, RoleAssignment::TABLE] as $table) {
        $row = rolesSchemaRows(999_999)[$table] + ['created_at' => now(), 'updated_at' => now()];

        try {
            DB::connection(TenantConnection::NAME)->table($table)->insert($row);

            $refused[$table] = false;
        } catch (QueryException) {
            $refused[$table] = true;
        }
    }

    expect($refused)->toBe([
        Role::TABLE_PERMISSIONS => true,
        RoleAssignment::TABLE => true,
    ]);
});

it('takes a role\'s grants with it, and refuses to delete a role somebody holds', function (): void {
    rolesSchemaTenant();

    $granted = TenantRoleRowsInTests::role('shape-cascade');
    TenantRoleRowsInTests::grant($granted, 'core.roles.view');

    // A role's grants are part of the role, so they go with it. Counted for
    // this role alone: a created tenant now arrives already seeded with the
    // three built-in roles and their six grants (task T5).
    $granted->delete();

    expect(DB::connection(TenantConnection::NAME)
        ->table(Role::TABLE_PERMISSIONS)
        ->where('role_id', $granted->getKey())
        ->count())->toBe(0);

    $held = TenantRoleRowsInTests::role('shape-restrict');
    TenantRoleRowsInTests::assign($held, 4242);

    // A person's access is not part of the role. Stripping it silently is how
    // somebody loses access with no entry anybody reads, so the database refuses
    // the delete until the assignment is removed deliberately — which the task
    // that ships role deletion has to do, and audit.
    expect(fn () => $held->delete())->toThrow(QueryException::class)
        ->and(DB::connection(TenantConnection::NAME)->table(Role::TABLE)->where('id', $held->getKey())->count())
        ->toBe(1);
});

it('accepts an assignment for an identity that does not exist, because no foreign key can cross the database boundary', function (): void {
    rolesSchemaTenant();

    $role = TenantRoleRowsInTests::role('shape-dangling');

    // Asserted as a gap, not as a feature. The identity lives in the landlord
    // database, reached by a different MySQL account, so no foreign key is
    // possible (decisions 0003 and 0004). Nothing in Phase 2 deletes an
    // identity, and the gate resolves the identity centrally before it reads an
    // assignment, so a dangling row grants nothing.
    TenantRoleRowsInTests::assign($role, 999_999_999);

    expect(DB::connection(TenantConnection::NAME)->table(RoleAssignment::TABLE)->count())->toBe(1);
});
