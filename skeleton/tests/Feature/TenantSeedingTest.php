<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Access\BuiltInRoles;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Models\Tenant\Role;
use OpenTibbStack\Core\Models\Tenant\RoleAssignment;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use OpenTibbStack\Core\Tenancy\SeedingRefusal;
use OpenTibbStack\Core\Tenancy\SeedTenantDefaults;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use OpenTibbStack\Core\Tenancy\TenantSeedingRefused;
use Tests\Support\CleansLandlordRows;
use Tests\Support\CreatesTenantsForReal;

/*
 * A new practice comes out of creation with its three built-in roles, their
 * permissions and no users (MASTERPLAN Phase 2 deliverables 7 and 15, decisions
 * 0004, 0018 and 0019, task T5).
 *
 * This is the Phase 2 acceptance check carried forward from Phase 1 deliverable
 * 4: "a tenant created by ots:create-tenant comes out with the three built-in
 * roles, their permissions and no users". The window the rows are written
 * through is `TenantSeedWindowTest`'s subject; this file is what gets written,
 * what is audited, and what happens on a second run.
 *
 * ## Economy
 *
 * One created tenant per test, and most assertions are grouped into one so the
 * file costs three provisioned databases rather than one per claim.
 *
 * Fixture role names are opaque strings, never a person's name (AGENTS.md rule
 * 11).
 */

uses(CleansLandlordRows::class, CreatesTenantsForReal::class);

beforeEach(function (): void {
    $this->prepareRealTenantCreation();
});

afterEach(function (): void {
    $this->cleanUpRealTenants();
});

/**
 * The seeded roles, as `name => built_in`, read on the tenant connection.
 *
 * @return array<string, bool>
 */
function seededRoles(): array
{
    $roles = [];

    foreach (DB::connection(TenantConnection::NAME)->table(Role::TABLE)->orderBy('id')->get() as $row) {
        $roles[(string) $row->name] = (bool) $row->built_in;
    }

    return $roles;
}

/**
 * The seeded grants, as `role name => list of permissions`.
 *
 * Read through a join on ids, because the grant rows carry a role id and a
 * permission and nothing else.
 *
 * @return array<string, list<string>>
 */
function seededGrants(): array
{
    $rows = DB::connection(TenantConnection::NAME)
        ->table(Role::TABLE_PERMISSIONS)
        ->join(Role::TABLE, Role::TABLE.'.id', '=', Role::TABLE_PERMISSIONS.'.role_id')
        ->orderBy(Role::TABLE_PERMISSIONS.'.id')
        ->get([Role::TABLE.'.name as role', Role::TABLE_PERMISSIONS.'.permission as permission']);

    $grants = [];

    foreach ($rows as $row) {
        $grants[(string) $row->role][] = (string) $row->permission;
    }

    return $grants;
}

/**
 * The audit entries one action wrote in this test, oldest first.
 *
 * Scoped to the entries written after the test's own baseline. The audit log is
 * append-only, so the entries of every earlier test in the process are still in
 * the table (task P2-T0d); the only writer after the baseline is the code under
 * test, which is exactly what the counts below mean.
 *
 * @return list<AuditEntry>
 */
function seedingEntries(string $action, int $baseline): array
{
    return AuditEntry::query()
        ->where('id', '>', $baseline)
        ->where('action', $action)
        ->orderBy('id')
        ->get()
        ->all();
}

it('comes out of creation with the three built-in roles, their permissions and no users', function (): void {
    $tenant = app(CreateTenant::class)->create('Seeded Medical Centre', 'seeded');

    $tenant->makeCurrent();

    expect(seededRoles())->toBe([
        BuiltInRoles::TENANT_ADMIN => true,
        BuiltInRoles::DOCTOR => true,
        BuiltInRoles::STAFF => true,
    ])
        ->and(seededGrants())->toBe(BuiltInRoles::definitions())
        // "and no users": seeding writes no assignment, and the window it runs
        // in refuses the table outright.
        ->and(DB::connection(TenantConnection::NAME)->table(RoleAssignment::TABLE)->count())->toBe(0)
        // The tenant is usable at the end of creation, which is what makes the
        // rows above a practice's rows rather than a half-built state.
        ->and($tenant->fresh()?->getAttribute('state')->value)->toBe('active');
});

it('audits one entry per seeded role, by id, with no role name anywhere', function (): void {
    $tenant = app(CreateTenant::class)->create('Audited Seeding Centre', 'auditedseeding');

    $tenant->makeCurrent();

    $ids = DB::connection(TenantConnection::NAME)
        ->table(Role::TABLE)
        ->orderBy('id')
        ->pluck('id')
        ->map(static fn (mixed $id): string => (string) $id)
        ->all();

    $entries = seedingEntries(SeedTenantDefaults::AUDIT_ACTION_ROLE_CREATED, $this->landlordAuditBaseline);

    expect($entries)->toHaveCount(3)
        ->and(array_map(static fn (AuditEntry $entry): ?string => $entry->getAttribute('subject_id'), $entries))
        ->toBe($ids)
        ->and(array_map(static fn (AuditEntry $entry): string => (string) $entry->getAttribute('subject_type'), $entries))
        ->toBe(array_fill(0, 3, SeedTenantDefaults::AUDIT_SUBJECT))
        ->and(array_map(static fn (AuditEntry $entry): ?int => $entry->getAttribute('tenant_id'), $entries))
        ->toBe(array_fill(0, 3, $tenant->id))
        // The context carries the flag and the permission names, which are code
        // constants printed in CorePermissions.php. It never carries the role's
        // own name.
        ->and(array_map(static fn (AuditEntry $entry): mixed => $entry->getAttribute('context'), $entries))
        ->toBe([
            ['built_in' => true, 'permissions' => BuiltInRoles::definitions()[BuiltInRoles::TENANT_ADMIN]],
            ['built_in' => true, 'permissions' => BuiltInRoles::definitions()[BuiltInRoles::DOCTOR]],
            ['built_in' => true, 'permissions' => BuiltInRoles::definitions()[BuiltInRoles::STAFF]],
        ])
        // No grant entry: a grant written in the same run as its role is part of
        // that role's own entry.
        ->and(seedingEntries(SeedTenantDefaults::AUDIT_ACTION_PERMISSION_GRANTED, $this->landlordAuditBaseline))
        ->toBe([]);

    // Nothing in any column of any entry, encrypted or plain, holds a built-in
    // role name (Max, task T4). Read as raw rows so a cast cannot hide a value.
    $raw = DB::connection(LandlordMigrations::CONNECTION)
        ->table('landlord_audit')
        ->get();

    $serialised = json_encode($raw, JSON_THROW_ON_ERROR);

    foreach (BuiltInRoles::names() as $name) {
        expect($serialised)->not->toContain($name);
    }
});

it('writes nothing and audits nothing on a second run', function (): void {
    $tenant = app(CreateTenant::class)->create('Idempotent Centre', 'idempotent');

    $before = AuditEntry::query()->count();

    // The tenant is active by now, so this run needs no window at all: what is
    // being tested is the writer, not the gate.
    app(SeedTenantDefaults::class)->seed($tenant);

    $tenant->makeCurrent();

    expect(seededRoles())->toHaveCount(3)
        ->and(DB::connection(TenantConnection::NAME)->table(Role::TABLE_PERMISSIONS)->count())->toBe(6)
        ->and(AuditEntry::query()->count())->toBe($before);
});

it('refuses to seed onto a role that carries a built-in name without being built in', function (): void {
    $tenant = app(CreateTenant::class)->create('Taken Name Centre', 'takenname');

    $tenant->makeCurrent();

    $connection = DB::connection(TenantConnection::NAME);

    // Make the collision an operator could make: the seeded row is gone and a
    // custom role holds the name. Both statements are permitted because the
    // tenant is active.
    $connection->table(Role::TABLE)->where('name', BuiltInRoles::DOCTOR)->delete();
    $connection->table(Role::TABLE)->insert([
        'name' => BuiltInRoles::DOCTOR,
        'built_in' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $customId = (int) $connection->table(Role::TABLE)->where('name', BuiltInRoles::DOCTOR)->value('id');

    $before = AuditEntry::query()->count();

    $caught = null;

    try {
        app(SeedTenantDefaults::class)->seed($tenant);
    } catch (TenantSeedingRefused $exception) {
        $caught = $exception;
    }

    // The seeder gives up the current tenant in a `finally`, including on the
    // way out of a refusal, so the reads below pick it up again — which is also
    // the proof that it does.
    $tenant->makeCurrent();

    expect($caught)->toBeInstanceOf(TenantSeedingRefused::class)
        ->and($caught?->refusal)->toBe(SeedingRefusal::BuiltInNameTaken)
        // The id is named, the name is not.
        ->and($caught?->getMessage())->toContain((string) $customId)
        ->and($caught?->getMessage())->not->toContain(BuiltInRoles::DOCTOR)
        // Nothing was granted onto the custom row and nothing was audited.
        ->and($connection->table(Role::TABLE_PERMISSIONS)->where('role_id', $customId)->count())->toBe(0)
        ->and(AuditEntry::query()->count())->toBe($before);
});

it('lets no driver exception out of the writer, in the message or under it', function (): void {
    // The catch the roles migration says the first writer owes. MySQL builds its
    // duplicate-key message out of the colliding value, which on `roles.name` is
    // a role name, so no QueryException from either table may be rendered,
    // attached or reported. A missing table is the same shape and can be made to
    // happen on purpose.
    $tenant = app(CreateTenant::class)->create('Broken Table Centre', 'brokentable');

    $tenant->makeCurrent();

    $connection = DB::connection(TenantConnection::NAME);

    // Permitted: the tenant is active, which the gate never restricts. Both
    // tables that point at `roles` go first, because their foreign keys would
    // otherwise refuse the drop.
    $connection->statement('drop table `'.Role::TABLE_PERMISSIONS.'`');
    $connection->statement('drop table `'.RoleAssignment::TABLE.'`');
    $connection->statement('drop table `'.Role::TABLE.'`');

    $caught = null;

    try {
        app(SeedTenantDefaults::class)->seed($tenant);
    } catch (TenantSeedingRefused $exception) {
        $caught = $exception;
    }

    $messages = [];

    for ($link = $caught; $link !== null; $link = $link->getPrevious()) {
        $messages[] = $link->getMessage();
    }

    $chain = implode("\n", $messages);

    expect($caught)->toBeInstanceOf(TenantSeedingRefused::class)
        ->and($caught?->refusal)->toBe(SeedingRefusal::WriteFailed)
        // Two links: the refusal, and DriverDiagnosis's codes. The driver's own
        // exception is not in the chain at all — it cannot be, because
        // DriverDiagnosis builds a fresh one.
        ->and($messages)->toHaveCount(2)
        ->and($messages[1])->toContain('The driver reported')
        ->and($chain)->not->toContain('select')
        ->and($chain)->not->toContain('Connection:')
        ->and($chain)->not->toContain($tenant->getAttribute('database'));

    foreach (BuiltInRoles::names() as $name) {
        expect($chain)->not->toContain($name);
    }
});

it('keeps one practice\'s roles out of another\'s', function (): void {
    // AGENTS.md rule 9, for the rows this task writes: two tenants, each seeded
    // by its own creation, and neither read reaches the other's database.
    $first = app(CreateTenant::class)->create('First Seeded Centre', 'seededone');
    $second = app(CreateTenant::class)->create('Second Seeded Centre', 'seededtwo');

    $first->makeCurrent();

    $firstIds = DB::connection(TenantConnection::NAME)->table(Role::TABLE)->orderBy('id')->pluck('id')->all();
    $firstRoles = seededRoles();

    $second->makeCurrent();

    $secondIds = DB::connection(TenantConnection::NAME)->table(Role::TABLE)->orderBy('id')->pluck('id')->all();

    expect($firstRoles)->toBe(seededRoles())
        // The same three names in both, and three rows in each: a leak would
        // show up as six.
        ->and(count($firstIds))->toBe(3)
        ->and(count($secondIds))->toBe(3)
        // Each set of entries names its own tenant.
        ->and(AuditEntry::query()
            ->where('action', SeedTenantDefaults::AUDIT_ACTION_ROLE_CREATED)
            ->where('tenant_id', $first->id)
            ->count())->toBe(3)
        ->and(AuditEntry::query()
            ->where('action', SeedTenantDefaults::AUDIT_ACTION_ROLE_CREATED)
            ->where('tenant_id', $second->id)
            ->count())->toBe(3);

    expect(Tenant::query()->count())->toBe(2);
});
