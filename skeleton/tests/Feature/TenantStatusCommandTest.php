<?php

declare(strict_types=1);

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\MigrationLock;
use OpenTibbStack\Core\Console\TenantOrphansCommand;
use OpenTibbStack\Core\Console\TenantStatusCommand;
use OpenTibbStack\Core\Database\ProvisioningConnection;
use OpenTibbStack\Core\Database\TenantObjectInventory;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\OrphanReport;
use OpenTibbStack\Core\Tenancy\TenantNames;
use OpenTibbStack\Core\Tenancy\TenantStatusRow;
use Spatie\Multitenancy\Contracts\IsTenant;
use Spatie\Multitenancy\Models\Tenant as VendorTenant;
use Tests\Support\ClearsMigrationLocks;
use Tests\Support\RefreshesLandlordDatabase;
use Tests\Support\RequiresRedis;

/*
 * `ots:tenant-status` against the real MySQL server, without creating a single
 * tenant database (Phase 1 task T12).
 *
 * The wiring, the refusals and the privacy rules. The classifier itself is
 * pinned in `packages/core/tests/Unit/TenantStatusReportTest.php`, where the
 * inventory is a literal, and the schema axis is proved against real tenant
 * databases in `tests/Feature/TenantStatusRealTest.php`.
 *
 * ## Why nothing here asserts a clean server
 *
 * For the reason `TenantOrphansCommandTest` gives in full: this suite runs
 * against a development MySQL server holding empty `ots_t_<id>_testing` schemas
 * from earlier runs, because nothing could drop a tenant database before task
 * T9b and a run killed hard still leaves one. So every assertion is filtered to
 * the rows this test wrote, and "exit 0 on a whole-platform run" is asserted
 * nowhere — it is a property of the machine. A narrowed run, which answers for
 * the tenants it was given, is the one whose exit code is asserted.
 *
 * The rows here are written by hand and point at databases that do not exist,
 * which is what a creation that failed at its `database` step leaves. Nothing in
 * this file runs a CREATE, a DROP, a GRANT or an ALTER, so it adds no leftover
 * of its own.
 */

uses(RefreshesLandlordDatabase::class, ClearsMigrationLocks::class, RequiresRedis::class);

/**
 * The practice name every row here is written with. Distinctive on purpose: it
 * is asserted absent from every byte of output (decision 0015).
 */
const T12_PRACTICE = 'Quarryfield Osteopathy Rooms';

/**
 * The tenant database password every row here is written with. Distinctive for
 * the same reason, and asserted absent too (AGENTS.md rule 12).
 */
const T12_PASSWORD = 'deadbeefcafe0123456789abcdef4242';

/**
 * One tenant row, with the names its own id derives.
 *
 * @param  array<string, mixed>  $overrides
 */
function t12TenantRow(int $id, array $overrides = []): Tenant
{
    $names = app(TenantNames::class);

    $tenant = new Tenant;

    $tenant->forceFill(array_merge([
        'id' => $id,
        // tenants.name is encrypted data (decision 0015): a made-up practice
        // name, written and never read back.
        'name' => T12_PRACTICE,
        'subdomain' => 'status-'.$id,
        'database' => $names->database($id),
        'db_username' => $names->account($id),
        'db_password' => T12_PASSWORD,
        'state' => TenantState::Active,
    ], $overrides));

    $tenant->save();

    return $tenant;
}

/**
 * Prove a tenant id's derived database name is free on this server.
 *
 * Fails the test rather than choosing another id, exactly as
 * `TenantOrphansCommandTest` does: an id that is taken means the server is not
 * in the state this test needs, and working around it silently would hide that.
 */
function t12RequireFreeDatabase(int $id): void
{
    $database = app(TenantNames::class)->database($id);

    $existing = DB::connection(app(ProvisioningConnection::class)->prepare())->select(
        'select schema_name as name from information_schema.schemata where schema_name = ?',
        [$database],
    );

    if ($existing !== []) {
        test()->fail(sprintf(
            'This test needs the database [%s] to be absent, and it exists on this server. A leftover from an '
            .'earlier run is holding the name — skeleton/README.md, "Tenants created by the test suite".',
            $database,
        ));
    }
}

/**
 * Run the command with `--json` and hand back the exit code and the report.
 *
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: array<string, mixed>}
 */
function t12Run(array $options = []): array
{
    $exit = Artisan::call('ots:tenant-status', array_merge(['--json' => true], $options));

    /** @var array<string, mixed> $report */
    $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    return [$exit, $report];
}

/**
 * One tenant's line in a JSON report, by id.
 *
 * Fails the test when the line is absent rather than handing back null: every
 * caller here has just written that row, so a missing line is the failure and
 * not something to assert around.
 *
 * @param  array<string, mixed>  $report
 * @return array<string, mixed>
 */
function t12LineFor(array $report, int $id): array
{
    /** @var list<array<string, mixed>> $tenants */
    $tenants = $report['tenants'] ?? [];

    foreach ($tenants as $tenant) {
        if (($tenant['id'] ?? null) === $id) {
            return $tenant;
        }
    }

    test()->fail(sprintf('The report holds no line for tenant [%d].', $id));

    return [];
}

/**
 * The audit entries written after one point, so a baseline can be taken before
 * a run.
 *
 * `RefreshesLandlordDatabase` runs `ots:migrate-landlord` in every setUp, and
 * that writes audit entries of its own, so "no entry" is only ever "no new
 * entry" here. The same baseline `SetTenantStateCommandTest` takes.
 */
function t12AuditIdBaseline(): int
{
    return (int) (AuditEntry::query()->max('id') ?? 0);
}

it('is registered', function (): void {
    expect(Artisan::all())->toHaveKey('ots:tenant-status');
});

it('reports a tenant by id, subdomain and state, whatever its state', function (TenantState $state): void {
    $tenant = t12TenantRow(910_000_001, ['state' => $state]);

    [, $report] = t12Run(['--tenant' => [(string) $tenant->id], '--skip-schema' => true]);

    $line = t12LineFor($report, $tenant->id);

    expect($line['subdomain'])->toBe('status-910000001')
        ->and($line['state'])->toBe($state->value);
})->with([
    'active' => [TenantState::Active],
    'read-only' => [TenantState::ReadOnly],
    // The two `ots:migrate-tenants` does not cover by default, and so the two a
    // status report exists for.
    'suspended' => [TenantState::Suspended],
    'exited' => [TenantState::Exited],
]);

it('reports a tenant whose own database cannot be reached as unreachable, and still reports the rest',
    function (): void {
        // Two rows with credentials MySQL will refuse instantly. Neither waits on
        // anything: a refused connection fails at once, and only a host that
        // never answers waits for the driver default.
        $first = t12TenantRow(910_000_011);
        $second = t12TenantRow(910_000_012);

        [$exit, $report] = t12Run(['--tenant' => [(string) $first->id, (string) $second->id]]);

        expect(t12LineFor($report, $first->id)['schema'])->toBe(TenantStatusRow::SCHEMA_UNREACHABLE)
            // The second tenant got its turn: one tenant failing does not stop
            // the run.
            ->and(t12LineFor($report, $second->id)['schema'])->toBe(TenantStatusRow::SCHEMA_UNREACHABLE)
            ->and($exit)->toBe(TenantStatusCommand::FAILURE);
    });

it('reports the orphan findings for a tenant whose database is missing', function (): void {
    t12RequireFreeDatabase(910_000_021);

    $tenant = t12TenantRow(910_000_021);

    [$exit, $report] = t12Run(['--tenant' => [(string) $tenant->id], '--skip-schema' => true]);

    $line = t12LineFor($report, $tenant->id);

    // The row names a database that does not exist, which is what the
    // `database` step of a failed creation leaves.
    expect($line['findings'])->toContain(OrphanReport::ROW_WITHOUT_DATABASE)
        ->and($exit)->toBe(TenantStatusCommand::FAILURE);
});

it('never prints the practice name or the password, in the table or the json', function (): void {
    $tenant = t12TenantRow(910_000_031);

    Artisan::call('ots:tenant-status', ['--tenant' => [(string) $tenant->id], '--skip-schema' => true]);

    $table = Artisan::output();

    [, $report] = t12Run(['--tenant' => [(string) $tenant->id], '--skip-schema' => true]);

    $json = json_encode($report, JSON_THROW_ON_ERROR);

    expect($table)->not->toContain(T12_PRACTICE)
        ->and($table)->not->toContain(T12_PASSWORD)
        ->and($json)->not->toContain(T12_PRACTICE)
        ->and($json)->not->toContain(T12_PASSWORD)
        // Nor the two infrastructure names, which this report leaves out
        // altogether even though the orphan report may print them.
        ->and($table)->not->toContain(app(TenantNames::class)->database($tenant->id))
        ->and($json)->not->toContain(app(TenantNames::class)->account($tenant->id));
});

it('reports the schema axis as not checked when it is skipped, and never as current', function (): void {
    $tenant = t12TenantRow(910_000_041);

    [, $report] = t12Run(['--tenant' => [(string) $tenant->id], '--skip-schema' => true]);

    expect($report['schema_checked'])->toBeFalse()
        ->and(t12LineFor($report, $tenant->id)['schema'])->toBe(TenantStatusRow::SCHEMA_NOT_CHECKED);

    Artisan::call('ots:tenant-status', ['--tenant' => [(string) $tenant->id], '--skip-schema' => true]);

    expect(Artisan::output())->toContain('No tenant database was read');
});

it('reports the account axis as not checked when it is skipped', function (): void {
    $tenant = t12TenantRow(910_000_051);

    [, $report] = t12Run([
        '--tenant' => [(string) $tenant->id],
        '--skip-schema' => true,
        '--skip-accounts' => true,
    ]);

    expect($report['accounts_checked'])->toBeFalse();

    Artisan::call('ots:tenant-status', [
        '--tenant' => [(string) $tenant->id],
        '--skip-schema' => true,
        '--skip-accounts' => true,
    ]);

    expect(Artisan::output())->toContain('The MySQL accounts were not checked');
});

it('names a tenant by subdomain as well as by id', function (): void {
    $tenant = t12TenantRow(910_000_061);

    [, $report] = t12Run(['--tenant' => ['status-910000061'], '--skip-schema' => true]);

    expect(t12LineFor($report, $tenant->id)['id'])->toBe($tenant->id)
        ->and($report['tenants_reported'])->toBe(1)
        // Classified over every row, so another tenant's database is not
        // reported as a leftover just because it was not asked about.
        ->and($report['tenants_classified'])->toBeGreaterThanOrEqual(1);
});

it('counts a leftover with no tenant row instead of naming it', function (): void {
    $tenant = t12TenantRow(910_000_071);

    [, $report] = t12Run(['--tenant' => [(string) $tenant->id], '--skip-schema' => true]);

    /** @var array<string, int> $leftovers */
    $leftovers = $report['leftovers_without_row'] ?? [];

    // This development server holds leftovers from earlier runs, and their
    // names are nowhere in this report — only a count per finding.
    foreach (array_keys($leftovers) as $finding) {
        expect($finding)->toBeIn([
            OrphanReport::DATABASE_WITHOUT_ROW,
            OrphanReport::ACCOUNT_WITHOUT_ROW,
        ]);
    }

    expect(json_encode($report, JSON_THROW_ON_ERROR))->not->toContain('_testing');
});

it('writes nothing at all', function (): void {
    $tenant = t12TenantRow(910_000_081);
    $before = $tenant->state;
    $baseline = t12AuditIdBaseline();

    $statements = [];

    DB::listen(static function (QueryExecuted $query) use (&$statements): void {
        $statements[] = strtoupper($query->sql);
    });

    t12Run(['--tenant' => [(string) $tenant->id]]);

    foreach ($statements as $statement) {
        expect($statement)
            ->not->toStartWith('INSERT')
            ->not->toStartWith('UPDATE')
            ->not->toStartWith('DELETE')
            ->not->toStartWith('CREATE')
            ->not->toStartWith('DROP')
            ->not->toStartWith('ALTER')
            ->not->toStartWith('GRANT')
            ->not->toStartWith('TRUNCATE');
    }

    // No audit entry (AGENTS.md rules 18 and 19 list neither a read-only report
    // nor anything this command does), no state change, no tenant left current.
    expect(AuditEntry::query()->where('id', '>', $baseline)->get())->toHaveCount(0)
        ->and(Tenant::query()->find($tenant->id)?->state)->toBe($before)
        ->and(Tenant::current())->toBeNull();
});

it('takes no migration lock, so it answers while a migration run holds one', function (): void {
    $this->requireRedis();
    $this->clearMigrationLocks();

    $tenant = t12TenantRow(910_000_091);

    // The owner token a migration run on another app server would have left.
    $foreign = 'web-02:41823:'.bin2hex(random_bytes(8));

    expect(app(MigrationLock::class)->take(MigrationLock::KEY_TENANTS, $foreign))->not->toBeNull();

    try {
        [, $report] = t12Run(['--tenant' => [(string) $tenant->id], '--skip-schema' => true]);

        // Answered, and the lock is still the other run's: this command neither
        // waited for it nor took it.
        expect(t12LineFor($report, $tenant->id)['id'])->toBe($tenant->id)
            ->and(app(MigrationLock::class)->holder(MigrationLock::KEY_TENANTS)['owner'])->toBe($foreign);
    } finally {
        $this->clearMigrationLocks();
    }
});

// --- Refusals ---------------------------------------------------------------

it('refuses a tenant model that is not the OTS one, and checks nothing', function (): void {
    // Spatie's own model satisfies IsTenant and carries none of the OTS columns
    // this command reads, so a report built from it would be a report about
    // nothing.
    app()->instance(IsTenant::class, new VendorTenant);

    $exit = Artisan::call('ots:tenant-status');

    expect($exit)->toBe(TenantStatusCommand::INCOMPLETE)
        ->and(Artisan::output())->toContain('is not the OTS landlord tenant model');
});

it('refuses when the migration repository table is not configured', function (): void {
    config(['database.migrations' => null]);

    $exit = Artisan::call('ots:tenant-status');

    expect($exit)->toBe(TenantStatusCommand::INCOMPLETE)
        ->and(Artisan::output())->toContain('database.migrations');
});

it('refuses a named tenant that matches nothing, and checks nothing', function (): void {
    $exit = Artisan::call('ots:tenant-status', ['--tenant' => ['no-such-tenant']]);

    expect($exit)->toBe(TenantStatusCommand::INCOMPLETE)
        ->and(Artisan::output())->toContain('No tenant matches [no-such-tenant]');
});

it('refuses when the catalogue cannot be read, and prints no driver message', function (): void {
    $manager = static fn (): DatabaseManager => app(DatabaseManager::class);
    $connection = app(ProvisioningConnection::class);

    $inventory = new class($manager, $connection) extends TenantObjectInventory
    {
        public function schemas(): array
        {
            throw new RuntimeException('ots-catalogue-refusal-for-the-test');
        }
    };

    app()->instance(TenantObjectInventory::class, $inventory);

    $exit = Artisan::call('ots:tenant-status');
    $output = Artisan::output();

    expect($exit)->toBe(TenantStatusCommand::INCOMPLETE)
        ->and($output)->toContain(ProvisioningConnection::NAME)
        ->and($output)->toContain('Nothing was checked');
});

it('prints nothing from a driver exception, and still prints the configuration refusal', function (): void {
    $manager = static fn (): DatabaseManager => app(DatabaseManager::class);
    $connection = app(ProvisioningConnection::class);

    // A PDOException is a RuntimeException, and a driver message can carry the
    // host and the account name (AGENTS.md rules 11 and 12). An `instanceof`
    // test against QueryException would have let this one through.
    $marker = 'db-77.internal.example;ots_t_leaky_account';

    $driver = new class($manager, $connection) extends TenantObjectInventory
    {
        public function schemas(): array
        {
            throw new PDOException(
                'SQLSTATE[HY000] [1045] Access denied for user \'ots_t_leaky_account\'@\'db-77.internal.example\'',
            );
        }
    };

    app()->instance(TenantObjectInventory::class, $driver);

    $exit = Artisan::call('ots:tenant-status');
    $output = Artisan::output();

    expect($exit)->toBe(TenantStatusCommand::INCOMPLETE)
        ->and($output)->not->toContain('db-77.internal.example')
        ->and($output)->not->toContain('ots_t_leaky_account')
        ->and($output)->not->toContain('Access denied')
        ->and($output)->not->toContain($marker)
        // Only the pointer to the log, and nothing from the exception.
        ->and($output)->toContain('See the application log');

    // The one message that is still printed: the ProvisioningConnection
    // refusal, a sentence this framework wrote, thrown as a plain
    // RuntimeException.
    $refusal = 'Connection [provisioning] is not configured for this environment';

    $configuration = new class($manager, $connection) extends TenantObjectInventory
    {
        public function schemas(): array
        {
            throw new RuntimeException('Connection [provisioning] is not configured for this environment');
        }
    };

    app()->instance(TenantObjectInventory::class, $configuration);

    $exit = Artisan::call('ots:tenant-status');
    $output = Artisan::output();

    expect($exit)->toBe(TenantStatusCommand::INCOMPLETE)
        ->and($output)->toContain($refusal);
});

it('refuses when the MySQL accounts cannot be read, and names --skip-accounts', function (): void {
    $manager = static fn (): DatabaseManager => app(DatabaseManager::class);
    $connection = app(ProvisioningConnection::class);

    $inventory = new class($manager, $connection) extends TenantObjectInventory
    {
        public function accounts(string $like): array
        {
            throw new QueryException('provisioning', 'select 1', [], new RuntimeException('denied'));
        }
    };

    app()->instance(TenantObjectInventory::class, $inventory);

    $exit = Artisan::call('ots:tenant-status');
    $output = Artisan::output();

    expect($exit)->toBe(TenantStatusCommand::INCOMPLETE)
        ->and($output)->toContain(TenantOrphansCommand::ACCOUNT_GRANT)
        ->and($output)->toContain('--skip-accounts')
        // The driver's own message carries the statement and its bindings.
        ->and($output)->not->toContain('denied');
});
