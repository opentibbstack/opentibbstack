<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Exceptions\TenantWriteRefused;
use OpenTibbStack\Core\Models\Tenant\Role;
use OpenTibbStack\Core\Models\Tenant\RoleAssignment;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use Tests\Support\CreatesTenantsForReal;
use Tests\Support\RefreshesLandlordDatabase;
use Tests\Support\TenantRoleRowsInTests;

/*
 * A read-only practice refuses a write through the published tenant models
 * (decision 0008, MASTERPLAN Phase 1 deliverable 7, Phase 2 deliverable 6,
 * task T4).
 *
 * MASTERPLAN's Phase 1 acceptance check is "In `read-only`, a write attempt
 * through the UI, a procedural page and a model call all fail". `TenantWriteGate`
 * has been refusing statements since task T10; the **model call** leg had no
 * model to call until this task, and this file is that leg.
 *
 * ## No second guard, on purpose
 *
 * Nothing was added to `Role` or `RoleAssignment` to make this pass. A read-only
 * check inside a model event would be exactly the local decision
 * `TenantWorkStates` exists to prevent — one more list to disagree with the
 * first — and it would be bypassed by the query builder, a procedural page and a
 * raw statement. The enforcement stays on the connection, where "a write path
 * that never heard of this class is still refused" holds. What is proved here is
 * that the published models inherit it.
 *
 * ## Economy
 *
 * Three tenants for the whole file: one read-only, one active control, one
 * suspended. Every write shape is tried against the same tenant inside one test
 * and the outcomes are asserted as a keyed set, so a failure still names the
 * shape that got through. One tenant per shape would have cost eight.
 */

uses(RefreshesLandlordDatabase::class, CreatesTenantsForReal::class);

beforeEach(function (): void {
    $this->prepareRealTenantCreation();
});

afterEach(function (): void {
    $this->cleanUpRealTenants();
});

/**
 * A tenant holding one role, one grant and one assignment, left current in the
 * state asked for.
 *
 * The fixture rows are written while the tenant is still active, so the fixture
 * itself is never the thing under test. The state lives on the landlord row, so
 * moving it is not a tenant write and no state refuses it.
 *
 * @return int|string The role's key, which is how every write shape below finds
 *                    it: one of them renames it.
 */
function readOnlyRolesTenant(TenantState $state): int|string
{
    $tenant = app(CreateTenant::class)->create('Read Only Roles Practice', 'readonlyroles');

    $tenant->makeCurrent();

    $role = TenantRoleRowsInTests::role('readonly-existing');
    TenantRoleRowsInTests::grant($role, 'core.roles.view');
    TenantRoleRowsInTests::assign($role, 4242);

    $tenant->forceFill(['state' => $state]);
    $tenant->save();

    $tenant->makeCurrent();

    $key = $role->getKey();

    return is_int($key) || is_string($key) ? $key : 0;
}

/**
 * Every write shape a published tenant model offers, tried in turn.
 *
 * The existing role is fetched by key each time, never by name: one of the
 * shapes below renames it, and a lookup by name would then fail with a
 * "not found" that says nothing about the gate. Reading is permitted in every
 * state this file uses, so the fetch is never the thing that is refused.
 *
 * The order is the one an active tenant can carry out in full: a role that still
 * has an assignment cannot be deleted (the foreign key restricts, deliberately),
 * so the assignments and grants go first. That makes the active control a real
 * control rather than a list of calls that would fail anyway.
 *
 * @param  int|string  $roleId  The role the tenant already holds.
 * @return array<string, string> The shape, and what came back: the exception
 *                               class, or 'wrote' when nothing refused it.
 */
function readOnlyRoleWriteOutcomes(int|string $roleId): array
{
    $outcomes = [];

    $attempt = static function (string $shape, Closure $write) use (&$outcomes): void {
        try {
            $write();

            $outcomes[$shape] = 'wrote';
        } catch (Throwable $refusal) {
            $outcomes[$shape] = $refusal::class;
        }
    };

    $existing = static fn (): Role => Role::query()->findOrFail($roleId);

    $attempt('insert a role', static function (): void {
        $role = new Role;
        $role->forceFill(['name' => 'readonly-new', 'built_in' => false]);
        $role->save();
    });

    $attempt('update a role', static function () use ($existing): void {
        $role = $existing();
        $role->forceFill(['name' => 'readonly-renamed']);
        $role->save();
    });

    $attempt('update a role quietly', static function () use ($existing): void {
        // saveQuietly() runs inside withoutEvents(), so a model event could not
        // refuse it. The gate is not on the event pipeline, so it still does.
        $role = $existing();
        $role->forceFill(['built_in' => true]);
        $role->saveQuietly();
    });

    $attempt('update every role through the model\'s builder', static function (): void {
        Role::query()->whereKeyNot(0)->update(['built_in' => true]);
    });

    $attempt('insert a grant', static function () use ($existing): void {
        TenantRoleRowsInTests::grant($existing(), 'core.roles.manage');
    });

    $attempt('insert an assignment', static function () use ($existing): void {
        TenantRoleRowsInTests::assign($existing(), 4343);
    });

    $attempt('delete every assignment', static function (): void {
        RoleAssignment::query()->whereKeyNot(0)->delete();
    });

    $attempt('delete every grant', static function (): void {
        DB::connection(TenantConnection::NAME)->table(Role::TABLE_PERMISSIONS)->delete();
    });

    $attempt('delete a role', static function () use ($existing): void {
        $existing()->delete();
    });

    return $outcomes;
}

/**
 * How many rows each role table holds for the current tenant.
 *
 * @return array<string, int>
 */
function readOnlyRoleRowCounts(): array
{
    return [
        Role::TABLE => Role::query()->count(),
        Role::TABLE_PERMISSIONS => DB::connection(TenantConnection::NAME)->table(Role::TABLE_PERMISSIONS)->count(),
        RoleAssignment::TABLE => RoleAssignment::query()->count(),
    ];
}

it('refuses every write through the tenant models while a practice is read-only', function (): void {
    $roleId = readOnlyRolesTenant(TenantState::ReadOnly);

    $before = readOnlyRoleRowCounts();

    expect(readOnlyRoleWriteOutcomes($roleId))->toBe([
        'insert a role' => TenantWriteRefused::class,
        'update a role' => TenantWriteRefused::class,
        'update a role quietly' => TenantWriteRefused::class,
        'update every role through the model\'s builder' => TenantWriteRefused::class,
        'insert a grant' => TenantWriteRefused::class,
        'insert an assignment' => TenantWriteRefused::class,
        'delete every assignment' => TenantWriteRefused::class,
        'delete every grant' => TenantWriteRefused::class,
        'delete a role' => TenantWriteRefused::class,
    ]);

    // A thrown exception alone proves nothing was committed only if the rows say
    // so too. The gate runs before the driver sees the statement, so they do.
    expect(readOnlyRoleRowCounts())->toBe($before);
});

it('still lets a read-only practice read its own roles', function (): void {
    readOnlyRolesTenant(TenantState::ReadOnly);

    // Decision 0008: a practice in read-only is never cut off from its own
    // records. The gate permits a plain SELECT in every state that refuses
    // writes, so the models read and the grant filter works.
    $role = Role::query()->where('name', 'readonly-existing')->firstOrFail();

    // Four roles: the three a created tenant now arrives with, seeded by step 7
    // (task T5), and this file's own fixture role, which is the only one that is
    // not built in.
    expect(Role::query()->count())->toBe(4)
        ->and(Role::query()->where('built_in', false)->count())->toBe(1)
        ->and($role->grantedPermissionNames())->toBe(['core.roles.view'])
        ->and($role->assignments()->count())->toBe(1);
});

it('refuses every write through the tenant models while a practice is suspended', function (): void {
    $roleId = readOnlyRolesTenant(TenantState::Suspended);

    $before = readOnlyRoleRowCounts();

    // `suspended` refuses writes as well, and `CreateTenant` holds a tenant
    // there for the whole of its work — which is why the schema maintenance
    // window exists and why this task's migrations are pure DDL.
    expect(array_unique(array_values(readOnlyRoleWriteOutcomes($roleId))))->toBe([TenantWriteRefused::class])
        ->and(readOnlyRoleRowCounts())->toBe($before);
});

it('writes through the same model calls when the practice is active', function (): void {
    $roleId = readOnlyRolesTenant(TenantState::Active);

    // The control. Without it this file could pass because the calls themselves
    // are broken rather than because the gate refused them.
    expect(array_unique(array_values(readOnlyRoleWriteOutcomes($roleId))))->toBe(['wrote']);

    // What the sequence leaves behind: the three seeded roles (task T5) plus the
    // role it inserted, with every assignment and grant deleted — the seeded
    // grants included, because two of the shapes delete every row in their
    // table — and the original fixture role deleted last.
    expect(readOnlyRoleRowCounts())->toBe([
        Role::TABLE => 4,
        Role::TABLE_PERMISSIONS => 0,
        RoleAssignment::TABLE => 0,
    ]);
});
