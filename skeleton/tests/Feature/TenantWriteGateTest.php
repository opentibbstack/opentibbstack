<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Exceptions\TenantWriteRefused;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use OpenTibbStack\Core\Tenancy\TenantMigrations;
use OpenTibbStack\Core\Tenancy\TenantWriteGate;
use Tests\Support\CreatesTenantsForReal;
use Tests\Support\RefreshesLandlordDatabase;
use Tests\Support\T10MigrationFixtures;
use Tests\Support\UsesFixtureTenantMigrations;

/*
 * The read-only write gate, against the real MySQL server (decision 0008,
 * Phase 1 deliverable 7, task T10).
 *
 * Decision 0008: "`read-only` is enforced on the server for every write path,
 * not only in the UI." These are the statement-level cases: what the gate in
 * front of every statement on the tenant connection refuses, and what it still
 * serves, for a tenant whose state refuses writes.
 *
 * One tenant per test. The state is changed on the landlord row, which is not a
 * tenant write and is therefore never refused — and changing it between cases is
 * also what proves the gate reads the state rather than caching it for the
 * process.
 *
 * The probe table holds one opaque string. No personal or clinical data, ever,
 * not even made up (`AGENTS.md` rule 11).
 */

uses(RefreshesLandlordDatabase::class, CreatesTenantsForReal::class, UsesFixtureTenantMigrations::class);

beforeEach(function (): void {
    $this->prepareRealTenantCreation();
});

afterEach(function (): void {
    T10MigrationFixtures::forgetStatement();

    $this->restoreDatabasePath();
    $this->cleanUpRealTenants();
});

/**
 * The probe table inside the tenant database.
 */
const T10_PROBE_TABLE = 'ots_t10_probe';

/**
 * The marker column on it.
 */
const T10_PROBE_COLUMN = 'marker';

/**
 * Create a tenant, give it the probe table while it is still active, and leave
 * it current in the state asked for.
 *
 * The table is created while the tenant is active on purpose: an active tenant
 * permits every write, so the fixture itself is never the thing under test.
 */
function t10TenantIn(TenantState $state, string $subdomain = 'gatehouse'): Tenant
{
    $tenant = t10PlainTenantIn(TenantState::Active, $subdomain);

    Schema::connection(TenantConnection::NAME)->create(T10_PROBE_TABLE, function (Blueprint $table): void {
        $table->id();
        $table->string(T10_PROBE_COLUMN, 191);
    });

    return t10MoveTo($tenant, $state);
}

/**
 * Create a tenant and leave it current in the state asked for, with nothing in
 * its database but the migrator's own table.
 */
function t10PlainTenantIn(TenantState $state, string $subdomain = 'gatehouse'): Tenant
{
    $tenant = app(CreateTenant::class)->create('Gatehouse Medical Centre', $subdomain);

    $tenant->makeCurrent();

    return t10MoveTo($tenant, $state);
}

/**
 * Move a tenant to a state and make it current again carrying it.
 *
 * The state lives on the landlord row, so changing it is not a tenant write and
 * no state refuses it. Making the tenant current again afterwards is what a
 * request, a job and a per-tenant command each do by picking the row up afresh.
 */
function t10MoveTo(Tenant $tenant, TenantState $state): Tenant
{
    $tenant->forceFill(['state' => $state]);
    $tenant->save();

    $tenant->makeCurrent();

    return $tenant;
}

/**
 * Run one fixture migration case for a tenant, through the real
 * {@see TenantMigrations} — which is the only code that may open the write
 * gate's maintenance window.
 *
 * @return list<string> The migrations that ran.
 */
function t10Migrate(Tenant $tenant, string $case): array
{
    test()->useFixtureTenantMigrations(T10MigrationFixtures::databasePath(app(), $case));

    try {
        return app(TenantMigrations::class)->runFor($tenant);
    } finally {
        test()->restoreDatabasePath();
    }
}

/**
 * Whether a tenant's own migration history records one fixture case.
 *
 * A read, so it is served in every state. It is also the proof that the
 * migrator's INSERT into its own table was permitted inside the window: without
 * it the row would not be there.
 */
function t10Recorded(Tenant $tenant, string $case): bool
{
    $tenant->makeCurrent();

    return DB::connection(TenantConnection::NAME)
        ->table('migrations')
        ->where('migration', T10MigrationFixtures::MIGRATION[$case])
        ->count() === 1;
}

/**
 * The `tenant.write_refused` entries written so far.
 */
function t10RefusalEntries(): int
{
    return AuditEntry::query()->where('action', TenantWriteGate::AUDIT_ACTION)->count();
}

/**
 * How many rows the probe table holds, read on the tenant connection.
 */
function t10ProbeRows(): int
{
    return DB::connection(TenantConnection::NAME)->table(T10_PROBE_TABLE)->count();
}

it('refuses a write to a read-only tenant and still serves the read', function (): void {
    t10TenantIn(TenantState::ReadOnly);

    expect(fn (): bool => DB::connection(TenantConnection::NAME)
        ->table(T10_PROBE_TABLE)
        ->insert([T10_PROBE_COLUMN => 'ots-t10-write']))
        ->toThrow(TenantWriteRefused::class)
        // The read is served: a practice in read-only is never cut off from its
        // own records (decision 0008).
        ->and(t10ProbeRows())->toBe(0);
});

it('refuses a multi-statement string on a read-only tenant, through unprepared and statement', function (): void {
    t10TenantIn(TenantState::ReadOnly);

    $multi = 'select 1; insert into `'.T10_PROBE_TABLE.'` (`'.T10_PROBE_COLUMN.'`) values (\'ots-t10-second\')';

    // unprepared() reaches PDO::exec(), which runs every statement in the
    // string, so a gate that read only the first verb would let the second run.
    expect(fn (): bool => DB::connection(TenantConnection::NAME)->unprepared($multi))
        ->toThrow(TenantWriteRefused::class)
        ->and(fn (): bool => DB::connection(TenantConnection::NAME)->statement($multi))
        ->toThrow(TenantWriteRefused::class)
        ->and(t10ProbeRows())->toBe(0);
});

it('refuses a hidden write to a read-only tenant, however it is spelled', function (string $sql): void {
    t10TenantIn(TenantState::ReadOnly);

    expect(fn (): bool => DB::connection(TenantConnection::NAME)->statement($sql))
        ->toThrow(TenantWriteRefused::class)
        ->and(t10ProbeRows())->toBe(0);
})->with([
    'leading line comment' => "-- note\ndelete from `ots_t10_probe`",
    'leading block comment' => '/* note */ delete from `ots_t10_probe`',
    'comment inside the verb phrase' => 'delete /* x */ from `ots_t10_probe`',
    'executable comment' => '/*!50000 delete from `ots_t10_probe` */',
    'mixed case' => 'dElEtE FrOm `ots_t10_probe`',
    'leading whitespace' => "\n\t  update `ots_t10_probe` set `marker` = 'x'",
    'parenthesised' => '(delete from `ots_t10_probe`)',
    'common table expression' => 'with x as (select 1 as n) delete from `ots_t10_probe`',
    'insert' => "insert into `ots_t10_probe` (`marker`) values ('x')",
    'truncate' => 'truncate table `ots_t10_probe`',
    'schema change' => 'alter table `ots_t10_probe` add column `extra` int null',
]);

it('serves every read a read-only tenant makes', function (): void {
    $tenant = t10TenantIn(TenantState::ReadOnly);

    // A CTE read, a UNION read, the schema introspection Laravel compiles to a
    // select on information_schema, and Eloquent's own counting read.
    expect(DB::connection(TenantConnection::NAME)->select('with x as (select 1 as n) select * from x'))
        ->toHaveCount(1)
        ->and(DB::connection(TenantConnection::NAME)->select('select 1 as n union select 2 as n'))
        ->toHaveCount(2)
        ->and(Schema::connection(TenantConnection::NAME)->hasTable(T10_PROBE_TABLE))->toBeTrue()
        ->and(t10ProbeRows())->toBe(0)
        ->and($tenant->state)->toBe(TenantState::ReadOnly);
});

it('never restricts an active tenant: the same migration runs there and is refused read-only', function (): void {
    // Condition the window must satisfy: it only ever adds permission for a
    // tenant whose state refuses writes, and takes none away from an active one.
    // The migration backfills with an UPDATE, which the window does not permit.
    $active = t10PlainTenantIn(TenantState::Active, 'backfill-active');

    expect(t10Migrate($active, T10MigrationFixtures::BACKFILL))->toHaveCount(1)
        ->and(t10Recorded($active, T10MigrationFixtures::BACKFILL))->toBeTrue();

    $readOnly = t10MoveTo($active, TenantState::ReadOnly);

    // The same migration, now pending on a read-only tenant. Rolled back to
    // pending by dropping the table and its history row is not needed: a second
    // tenant is cheaper and proves it on a database the first run never touched.
    $second = t10PlainTenantIn(TenantState::ReadOnly, 'backfill-readonly');

    expect(fn (): array => t10Migrate($second, T10MigrationFixtures::BACKFILL))
        ->toThrow(TenantWriteRefused::class)
        ->and(t10Recorded($second, T10MigrationFixtures::BACKFILL))->toBeFalse()
        ->and($readOnly->state)->toBe(TenantState::ReadOnly);
});

it('permits an INSERT on the migrator own table inside the window, and on no other table', function (): void {
    // The window's narrowest rule. The migration creates a table and inserts a
    // row into it: the CREATE is permitted, the INSERT is not, because inside
    // the window an INSERT is permitted only on the migrator's own table.
    $readOnly = t10PlainTenantIn(TenantState::ReadOnly, 'insert-readonly');

    expect(fn (): array => t10Migrate($readOnly, T10MigrationFixtures::INSERT))
        ->toThrow(TenantWriteRefused::class);

    // The migrator's own INSERT is permitted inside the window: a migration that
    // writes no data of its own is recorded in the tenant's history, which is
    // that INSERT having run.
    $suspended = t10PlainTenantIn(TenantState::Suspended, 'fk-suspended');

    expect(t10Migrate($suspended, T10MigrationFixtures::FOREIGN_KEYS))->toHaveCount(1)
        ->and(t10Recorded($suspended, T10MigrationFixtures::FOREIGN_KEYS))->toBeTrue();
});

it('refuses a multi-table DELETE inside the window, whatever FROM names', function (): void {
    // The hole this closes: MySQL's multi-table DELETE names its targets
    // **before** FROM, so "the table after FROM is the migrations table" is
    // satisfied by a statement that deletes from another table entirely.
    $tenant = t10PlainTenantIn(TenantState::ReadOnly, 'delete-readonly');

    $refused = [
        'target before FROM' => 'DELETE probe FROM migrations JOIN probe ON 1=1',
        'aliased target before FROM' => 'DELETE p FROM migrations m JOIN probe p ON 1=1',
        'USING form' => 'DELETE FROM migrations USING migrations JOIN probe ON 1=1',
    ];

    foreach ($refused as $statement) {
        T10MigrationFixtures::$statement = $statement;

        expect(fn (): array => t10Migrate($tenant, T10MigrationFixtures::RAW))
            ->toThrow(TenantWriteRefused::class, 'plain single-table form')
            // A refused migration is not recorded, so the next form runs as
            // pending again rather than being skipped.
            ->and(t10Recorded($tenant, T10MigrationFixtures::RAW))->toBeFalse();
    }

    // And the one form the migrator itself uses, which a rollback needs, is
    // still permitted.
    T10MigrationFixtures::$statement = "delete from `migrations` where `migration` = 'ots-t10-absent'";

    expect(t10Migrate($tenant, T10MigrationFixtures::RAW))->toHaveCount(1)
        ->and(t10Recorded($tenant, T10MigrationFixtures::RAW))->toBeTrue();
});

it('refuses a schema-qualified target inside the window, for INSERT and for DELETE', function (): void {
    // The hole this closes (task T11): the window reads the identifier after
    // INTO and after FROM and compares it with the migrator's own table, and
    // that read used to stop at the first identifier — so `migrations.probe`
    // came back as `migrations` and satisfied a check meant for `migrations`,
    // while the statement wrote to a different table in a different schema.
    //
    // The identifier is now reported with its qualifier, so none of these is
    // the migrator's own table. They are refused by the gate before MySQL sees
    // them, which is why the tables they name need not exist.
    $tenant = t10PlainTenantIn(TenantState::ReadOnly, 'qualified-readonly');

    $refused = [
        'qualified INSERT' => 'insert into migrations.probe (`migration`, `batch`) values (\'x\', 1)',
        'qualified INSERT, both halves quoted' => 'insert into `migrations`.`probe` (`migration`) values (\'x\')',
        'one quoted identifier containing a dot' => 'insert into `migrations.probe` (`migration`) values (\'x\')',
        'qualified INSERT with the table as the schema' => 'insert into probe.migrations (`migration`) values (\'x\')',
        'qualified DELETE' => 'delete from migrations.probe where `migration` = \'x\'',
        'qualified DELETE, both halves quoted' => 'delete from `migrations`.`probe` where `migration` = \'x\'',
    ];

    foreach ($refused as $statement) {
        T10MigrationFixtures::$statement = $statement;

        expect(fn (): array => t10Migrate($tenant, T10MigrationFixtures::RAW))
            ->toThrow(TenantWriteRefused::class)
            // A refused migration is not recorded, so the next form runs as
            // pending again rather than being skipped.
            ->and(t10Recorded($tenant, T10MigrationFixtures::RAW))->toBeFalse();
    }

    // And the unqualified forms the migrator itself uses are still permitted,
    // so the fix refuses the qualified name and nothing else.
    T10MigrationFixtures::$statement = "delete from `migrations` where `migration` = 'ots-t11-absent'";

    expect(t10Migrate($tenant, T10MigrationFixtures::RAW))->toHaveCount(1)
        ->and(t10Recorded($tenant, T10MigrationFixtures::RAW))->toBeTrue();
});

it('writes one audit entry per unit of work, however many writes are refused', function (): void {
    $tenant = t10TenantIn(TenantState::ReadOnly);

    $before = t10RefusalEntries();

    foreach (range(1, 5) as $attempt) {
        try {
            DB::connection(TenantConnection::NAME)
                ->table(T10_PROBE_TABLE)
                ->insert([T10_PROBE_COLUMN => 'ots-t10-attempt-'.$attempt]);
        } catch (TenantWriteRefused) {
            // Counted through the audit log, not here.
        }
    }

    expect(t10RefusalEntries() - $before)->toBe(1);

    // A new unit of work: the tenant is forgotten and picked up again, the way
    // the end of a request, of a job and of one tenant's turn each do it.
    Tenant::forgetCurrent();
    $tenant->makeCurrent();

    try {
        DB::connection(TenantConnection::NAME)
            ->table(T10_PROBE_TABLE)
            ->insert([T10_PROBE_COLUMN => 'ots-t10-next-unit']);
    } catch (TenantWriteRefused) {
        // As above.
    }

    expect(t10RefusalEntries() - $before)->toBe(2)
        ->and(t10ProbeRows())->toBe(0);
});
