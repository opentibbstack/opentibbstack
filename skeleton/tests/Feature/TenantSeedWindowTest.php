<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Exceptions\TenantWriteRefused;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Models\Tenant\Role;
use OpenTibbStack\Core\Models\Tenant\RoleAssignment;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use OpenTibbStack\Core\Tenancy\TenantMaintenanceKey;
use OpenTibbStack\Core\Tenancy\TenantWriteGate;
use Tests\Support\CleansLandlordRows;
use Tests\Support\CreatesTenantsForReal;

/*
 * The seeding maintenance window, against the real MySQL server (decision 0019,
 * MASTERPLAN Phase 2 deliverable 15, task T5).
 *
 * Decision 0019 permits one verb into two tables while a tenant is suspended: a
 * plain `INSERT ... VALUES` into `roles` or `role_permissions`. This file is
 * every bound of that decision, one case each, plus the one that says the two
 * windows stay disjoint — the schema window still refusing a role-table INSERT.
 *
 * ## Why this file may name the key
 *
 * `TenantMaintenanceAllowlistTest` allows four files to name
 * `TenantMaintenanceKey` and now allows this one too, as "proves what the
 * seeding key permits" — the entry `BypassAllowlistTest` already carries for
 * `StatementPolicyTest`, and for the same reason. The schema window could be
 * proved through a fixture migration, because `TenantMigrations` runs whatever
 * SQL a migration contains; the seeding window has no such indirection, because
 * `SeedTenantDefaults` writes two fixed statements and nothing else. Proving the
 * bound therefore means opening the window here, and that is a line in a
 * reviewed allow-list rather than a seam in shipped code.
 *
 * ## Economy
 *
 * One suspended tenant for the whole file. Every shape is tried against it
 * inside one test and the outcomes are asserted as a keyed set, so a failure
 * still names the shape that got through — the economy `TenantRoleReadOnlyWriteTest`
 * uses. One tenant per shape would have cost more than twenty.
 *
 * Probe rows carry opaque fixture strings, never a person's name and never a
 * real practice role (AGENTS.md rule 11).
 */

uses(CleansLandlordRows::class, CreatesTenantsForReal::class);

beforeEach(function (): void {
    $this->prepareRealTenantCreation();
});

afterEach(function (): void {
    $this->cleanUpRealTenants();
});

/**
 * An opaque fixture role name, unique per probe.
 */
function t5Name(string $suffix): string
{
    return 'ots-t5-window-'.$suffix;
}

/**
 * Create a tenant and leave it current and suspended.
 *
 * It comes out of creation already seeded — three built-in roles and six grants
 * — so every probe here uses its own fixture names and never collides with
 * them.
 */
function t5SuspendedTenant(string $subdomain = 'seedwindow'): Tenant
{
    $tenant = app(CreateTenant::class)->create('Seed Window Medical Centre', $subdomain);

    $tenant->forceFill(['state' => TenantState::Suspended]);
    $tenant->save();

    $tenant->makeCurrent();

    return $tenant;
}

/**
 * Run work inside the seeding window.
 *
 * @template TReturn
 *
 * @param  Closure(): TReturn  $work
 * @return TReturn
 */
function t5InSeedWindow(Closure $work): mixed
{
    return app(TenantWriteGate::class)->during(TenantMaintenanceKey::forTenantSeed(), $work);
}

/**
 * Run work inside the schema window — the other purpose, for the disjointness
 * case.
 *
 * @template TReturn
 *
 * @param  Closure(): TReturn  $work
 * @return TReturn
 */
function t5InSchemaWindow(Closure $work): mixed
{
    return app(TenantWriteGate::class)->during(TenantMaintenanceKey::forTenantSchema(), $work);
}

/**
 * What the gate did with one probe: `permitted` or `refused`.
 *
 * Only `TenantWriteRefused` counts as a refusal. Any other throwable is a
 * broken probe and is allowed to fail the test loudly rather than being
 * recorded as a refusal the gate did not make.
 */
function t5Outcome(Closure $probe): string
{
    try {
        $probe();

        return 'permitted';
    } catch (TenantWriteRefused) {
        return 'refused';
    }
}

/**
 * Whether the gate let a probe through to MySQL, whatever MySQL then made of
 * it.
 *
 * For the one case whose statement is not portable: a table name in a case the
 * schema does not use. Windows MySQL folds table names and the insert succeeds;
 * Linux does not and the table is genuinely missing, so the driver refuses it.
 * Either way the gate's answer is the same, and the gate's answer is what this
 * file is about — a statement that reached the driver is a statement the gate
 * permitted.
 *
 * `QueryException` is therefore read as "permitted", and only there. Everywhere
 * else {@see t5Outcome()} lets a driver error fail the test loudly, because a
 * refusal the gate did not make must never be recorded as one.
 */
function t5GateOutcome(Closure $probe): string
{
    try {
        $probe();
    } catch (TenantWriteRefused) {
        return 'refused';
    } catch (QueryException) {
        return 'permitted';
    }

    return 'permitted';
}

/**
 * The tenant connection, with no database or credential named here.
 */
function seedWindowDb(): Connection
{
    return DB::connection(TenantConnection::NAME);
}

it('permits exactly the two role-table inserts the grammar emits, and nothing else', function (): void {
    t5SuspendedTenant();

    // The permitted shapes first, because the grant probe needs a role to point
    // at and the whole point is that the grammar's own statement is what gets
    // through.
    $permitted = t5InSeedWindow(function (): array {
        seedWindowDb()->table(Role::TABLE)->insert([
            ['name' => t5Name('a'), 'built_in' => false, 'created_at' => now(), 'updated_at' => now()],
            ['name' => t5Name('b'), 'built_in' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // A read inside the window, which was permitted before any window
        // existed and still is.
        $roleId = (int) seedWindowDb()->table(Role::TABLE)->where('name', t5Name('a'))->value('id');

        seedWindowDb()->table(Role::TABLE_PERMISSIONS)->insert([
            [
                'role_id' => $roleId,
                'permission' => 'core.roles.view',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        return ['role_id' => $roleId];
    });

    $roleId = $permitted['role_id'];

    expect($roleId)->toBeGreaterThan(0);

    $outcomes = t5InSeedWindow(fn (): array => [
        // Case 3: the table seeding may never write, because seeding creates no
        // users.
        'insert into role_assignments' => t5Outcome(fn () => seedWindowDb()
            ->table(RoleAssignment::TABLE)
            ->insert(['identity_id' => 4242, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()])),

        // Case 4: the migrator's own table belongs to the other window.
        'insert into the migrations table' => t5Outcome(fn () => seedWindowDb()
            ->table('migrations')
            ->insert(['migration' => 'ots_t5_probe', 'batch' => 99])),

        // Case 5: a qualified name is a different table (task T11), in the
        // grammar's own quoting.
        'insert into a qualified roles' => t5Outcome(fn () => seedWindowDb()
            ->table('other.'.Role::TABLE)
            ->insert(['name' => t5Name('qualified'), 'built_in' => false])),

        // Case 5a: the comparison is lowercased, so a case the grammar would
        // never emit still reads as the same table and is permitted rather than
        // refused for the wrong reason.
        //
        // Judged on the gate's answer alone, because the statement itself is not
        // portable: MySQL folds table names on Windows and does not on Linux, so
        // the same INSERT lands on a developer's machine and hits a missing
        // table in CI. Both outcomes mean the gate permitted it, which is the
        // claim. See t5GateOutcome().
        'insert into mixed-case ROLES' => t5GateOutcome(fn () => seedWindowDb()
            ->table(strtoupper(Role::TABLE))
            ->insert([
                ['name' => t5Name('mixed'), 'built_in' => false, 'created_at' => now(), 'updated_at' => now()],
            ])),

        // Case 6: no modifier at all between INSERT and INTO.
        'insert ignore' => t5Outcome(fn () => seedWindowDb()->insert(
            'insert ignore into `'.Role::TABLE.'` (`name`, `built_in`) values (?, ?)',
            [t5Name('ignore'), 0],
        )),

        // Case 7: the plain VALUES form only.
        'insert select' => t5Outcome(fn () => seedWindowDb()->insert(
            'insert into `'.Role::TABLE.'` (`name`, `built_in`) select ?, ?',
            [t5Name('select'), 0],
        )),

        // Case 8: an upsert is an UPDATE under another name.
        'insert on duplicate key update' => t5Outcome(fn () => seedWindowDb()->insert(
            'insert into `'.Role::TABLE.'` (`name`, `built_in`) values (?, ?) '
            .'on duplicate key update `built_in` = 1',
            [t5Name('upsert'), 0],
        )),

        // Case 9: REPLACE is its own verb.
        'replace into roles' => t5Outcome(fn () => seedWindowDb()->statement(
            'replace into `'.Role::TABLE.'` (`name`, `built_in`) values (?, ?)',
            [t5Name('replace'), 0],
        )),

        // Case 10: UPDATE never, DELETE never — in either form.
        'update roles' => t5Outcome(fn () => seedWindowDb()
            ->table(Role::TABLE)
            ->where('id', $roleId)
            ->update(['built_in' => true])),
        'delete from roles' => t5Outcome(fn () => seedWindowDb()
            ->table(Role::TABLE)
            ->where('id', $roleId)
            ->delete()),
        'multi-table delete from roles' => t5Outcome(fn () => seedWindowDb()->statement(
            'delete `'.Role::TABLE.'` from `'.Role::TABLE.'` where `id` = ?',
            [$roleId],
        )),

        // Case 11: DDL belongs to the schema window.
        'create table' => t5Outcome(fn () => seedWindowDb()->statement('create table `ots_t5_probe` (`id` int)')),
        'alter table' => t5Outcome(fn () => seedWindowDb()->statement(
            'alter table `'.Role::TABLE.'` add column `ots_t5_probe` int null',
        )),
        'drop table' => t5Outcome(fn () => seedWindowDb()->statement('drop table `'.Role::TABLE.'`')),
        'rename table' => t5Outcome(fn () => seedWindowDb()->statement(
            'rename table `'.Role::TABLE.'` to `ots_t5_probe`',
        )),
        'truncate roles' => t5Outcome(fn () => seedWindowDb()->statement('truncate `'.Role::TABLE.'`')),

        // The schema window's two literal statements are not this window's.
        'disable foreign key checks' => t5Outcome(fn () => seedWindowDb()->statement('SET FOREIGN_KEY_CHECKS=0;')),

        // Case 12: a permitted first verb does not carry a second statement.
        'two statements, the first permitted' => t5Outcome(fn () => seedWindowDb()->unprepared(
            'insert into `'.Role::TABLE.'` (`name`, `built_in`) values (\''.t5Name('multi').'\', 0); '
            .'delete from `'.Role::TABLE.'`',
        )),

        // Case 13: the read is always served.
        'select from roles' => t5Outcome(fn () => seedWindowDb()->table(Role::TABLE)->count()),
    ]);

    expect($outcomes)->toBe([
        'insert into role_assignments' => 'refused',
        'insert into the migrations table' => 'refused',
        'insert into a qualified roles' => 'refused',
        'insert into mixed-case ROLES' => 'permitted',
        'insert ignore' => 'refused',
        'insert select' => 'refused',
        'insert on duplicate key update' => 'refused',
        'replace into roles' => 'refused',
        'update roles' => 'refused',
        'delete from roles' => 'refused',
        'multi-table delete from roles' => 'refused',
        'create table' => 'refused',
        'alter table' => 'refused',
        'drop table' => 'refused',
        'rename table' => 'refused',
        'truncate roles' => 'refused',
        'disable foreign key checks' => 'refused',
        'two statements, the first permitted' => 'refused',
        'select from roles' => 'permitted',
    ])
        // The permitted shapes really landed and the refused ones really did
        // not. Counted by the two rows the portable INSERT wrote: the
        // mixed-case probe's row is deliberately not counted, because whether
        // it landed depends on the server's table-name folding and not on the
        // gate.
        ->and(seedWindowDb()
            ->table(Role::TABLE)
            ->whereIn('name', [t5Name('a'), t5Name('b')])
            ->count())->toBe(2)
        ->and(seedWindowDb()
            ->table(Role::TABLE)
            ->whereIn('name', [t5Name('qualified'), t5Name('ignore'), t5Name('select'), t5Name('upsert'), t5Name('replace'), t5Name('multi')])
            ->count())->toBe(0)
        ->and(seedWindowDb()->table(Role::TABLE_PERMISSIONS)->where('role_id', $roleId)->count())->toBe(1)
        ->and(seedWindowDb()->table(RoleAssignment::TABLE)->count())->toBe(0)
        // Case 17: one audit entry for the whole unit of work, however many
        // statements were refused. Counted after this test's own baseline: the
        // audit log is append-only, so an earlier test's refusal entries are
        // still in the table (task P2-T0d).
        ->and(AuditEntry::query()
            ->where('id', '>', $this->landlordAuditBaseline)
            ->where('action', TenantWriteGate::AUDIT_ACTION)
            ->count())->toBe(1);
});

it('does not let a column called updated_at read as an UPDATE', function (): void {
    t5SuspendedTenant('seedwindowstamps');

    // The grammar puts `created_at` and `updated_at` in the column list of every
    // row the seeder writes, and the window refuses a statement that names
    // UPDATE. The refusal reads whole words, so `UPDATED_AT` is not `UPDATE` —
    // asserted here rather than assumed, because a later reading of the same
    // rule as a substring search would break seeding everywhere at once.
    t5InSeedWindow(fn () => seedWindowDb()->table(Role::TABLE)->insert([
        ['name' => t5Name('stamps'), 'built_in' => false, 'created_at' => now(), 'updated_at' => now()],
    ]));

    expect(seedWindowDb()->table(Role::TABLE)->where('name', t5Name('stamps'))->count())->toBe(1);
});

it('keeps the two windows disjoint', function (): void {
    t5SuspendedTenant('seedwindowdisjoint');

    // The schema window gains nothing from decision 0019: it still permits no
    // INSERT into a role table, in either direction.
    $outcomes = t5InSchemaWindow(fn (): array => [
        'roles' => t5Outcome(fn () => seedWindowDb()->table(Role::TABLE)->insert([
            ['name' => t5Name('schema'), 'built_in' => false, 'created_at' => now(), 'updated_at' => now()],
        ])),
        'role_permissions' => t5Outcome(fn () => seedWindowDb()->table(Role::TABLE_PERMISSIONS)->insert([
            ['role_id' => 1, 'permission' => 'core.roles.view', 'created_at' => now(), 'updated_at' => now()],
        ])),
    ]);

    expect($outcomes)->toBe(['roles' => 'refused', 'role_permissions' => 'refused'])
        ->and(seedWindowDb()->table(Role::TABLE)->where('name', t5Name('schema'))->count())->toBe(0);
});

it('shuts the window again, whether the work returns or throws', function (): void {
    $tenant = t5SuspendedTenant('seedwindowshut');

    t5InSeedWindow(fn () => seedWindowDb()->table(Role::TABLE)->insert([
        ['name' => t5Name('shut'), 'built_in' => false, 'created_at' => now(), 'updated_at' => now()],
    ]));

    $insert = fn () => seedWindowDb()->table(Role::TABLE)->insert([
        ['name' => t5Name('after'), 'built_in' => false, 'created_at' => now(), 'updated_at' => now()],
    ]);

    expect($insert)->toThrow(TenantWriteRefused::class);

    // And after a throw from inside the window, which is what the `finally`
    // exists for.
    try {
        t5InSeedWindow(static function (): void {
            throw new RuntimeException('ots-t5-window-throw');
        });
    } catch (RuntimeException) {
        // The throw is the fixture, not the assertion.
    }

    expect($insert)->toThrow(TenantWriteRefused::class)
        ->and($tenant->state)->toBe(TenantState::Suspended);
});

it('adds nothing for an active tenant, which the gate never restricts', function (): void {
    $tenant = t5SuspendedTenant('seedwindowactive');

    $tenant->forceFill(['state' => TenantState::Active]);
    $tenant->save();
    $tenant->makeCurrent();

    $roleId = (int) seedWindowDb()->table(Role::TABLE)->where('built_in', true)->value('id');

    // Every one of these is refused inside the seeding window and permitted
    // here, because an active practice is never restricted by the gate at all.
    seedWindowDb()->table(RoleAssignment::TABLE)->insert([
        'identity_id' => 4242,
        'role_id' => $roleId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    seedWindowDb()->table(Role::TABLE)->where('id', $roleId)->update(['updated_at' => now()]);

    expect(seedWindowDb()->table(RoleAssignment::TABLE)->count())->toBe(1)
        // After this test's own baseline, for the reason in the case above.
        ->and(AuditEntry::query()
            ->where('id', '>', $this->landlordAuditBaseline)
            ->where('action', TenantWriteGate::AUDIT_ACTION)
            ->count())->toBe(0);
});
