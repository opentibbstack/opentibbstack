<?php

declare(strict_types=1);

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\TenantOrphansCommand;
use OpenTibbStack\Core\Database\ProvisioningConnection;
use OpenTibbStack\Core\Database\TenantObjectInventory;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\OrphanReport;
use OpenTibbStack\Core\Tenancy\TenantNames;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * `ots:tenant-orphans` against the real MySQL server, without creating a single
 * tenant database (Phase 1 task T6a).
 *
 * The rows here are written by hand onto the landlord connection and point at
 * databases and accounts that do not exist, which is exactly what a creation
 * that failed at the `database` or `account` step leaves behind. Nothing in
 * this file runs a CREATE, a DROP, a GRANT or an ALTER, so it adds no leftover
 * of its own.
 *
 * ## Why nothing here asserts a clean server
 *
 * This suite runs against a development MySQL server that holds hundreds of
 * empty `ots_t_<id>_testing` schemas from earlier runs — nothing can drop a
 * tenant database (task T-A1) — and `Tests\Support\CreatesTenantsForReal`
 * reuses ids from a random base, so the set changes between runs. Every
 * assertion below is therefore filtered to the rows this test wrote, by tenant
 * id, and the exit code is only ever asserted to be "found something" or "could
 * not complete". "Found nothing" and "exit 0" are asserted in
 * `tests/Unit/TenantOrphanReportTest.php`, where the inventory is a literal.
 *
 * The count of other leftovers on the server is not asserted anywhere, in any
 * direction: it is a property of the machine.
 *
 * ## The names these rows use must not exist
 *
 * A row pointing at a database that happens to exist would prove the opposite
 * of what the test is for. So `t6aFreeTenantId()` asks MySQL whether the
 * derived names are free and fails with a sentence naming them if they are not,
 * rather than skipping or quietly choosing another id.
 */

uses(RefreshesLandlordDatabase::class);

/**
 * The naming convention this run uses, from the container, so the test and the
 * command agree about the environment's suffix.
 */
function t6aCommandNames(): TenantNames
{
    return app(TenantNames::class);
}

/**
 * A tenant id whose derived database name is free on this server.
 *
 * Fails the test rather than choosing another id: an id that is taken means the
 * server is not in the state this test needs, and silently working around it
 * would hide that.
 */
function t6aFreeTenantId(int $id): int
{
    $names = t6aCommandNames();
    $database = $names->database($id);

    $connection = DB::connection(app(ProvisioningConnection::class)->prepare());

    $existing = $connection->select(
        'select schema_name as name from information_schema.schemata where schema_name = ?',
        [$database],
    );

    if ($existing !== []) {
        test()->fail(sprintf(
            'This test needs the database [%s] to be absent, and it exists on this server. Nothing can drop a '
            .'tenant database (task T-A1), so a leftover from an earlier run is holding the name. Drop it by '
            .'hand — skeleton/README.md, "Tenants created by the test suite" — or change the id this test uses.',
            $database,
        ));
    }

    return $id;
}

/**
 * Prove the account axis is readable where this test runs, and fail loudly if
 * it is not.
 *
 * `AGENTS.md` rule 27: no test skips itself. A test that quietly passed without
 * the grant would report the account findings as proved when nothing had been
 * proved.
 */
function t6aRequireAccountGrant(): void
{
    try {
        app(TenantObjectInventory::class)->accounts(
            TenantObjectInventory::likeFor(TenantNames::PREFIX, t6aCommandNames()->suffix),
        );
    } catch (QueryException) {
        test()->fail(sprintf(
            'This test proves a MySQL account finding, and the provisioning account cannot read mysql.user on '
            .'this server. Grant it [%s] — two non-secret columns, never a password hash. See '
            .'skeleton/README.md, "The provisioning credential".',
            TenantOrphansCommand::ACCOUNT_GRANT,
        ));
    }
}

/**
 * One tenant row, with the names its own id derives unless they are overridden.
 *
 * @param  array<string, mixed>  $overrides
 */
function t6aTenantRow(int $id, array $overrides = []): Tenant
{
    $names = t6aCommandNames();

    $tenant = new Tenant;

    $tenant->forceFill(array_merge([
        'id' => $id,
        // tenants.name is encrypted data (decision 0015). A made-up practice
        // name, written and never read back.
        'name' => 'Orphan Practice '.$id,
        'subdomain' => 'orphan-'.$id,
        'database' => $names->database($id),
        'db_username' => $names->account($id),
        'db_password' => str_repeat('a', 32),
        'state' => TenantState::Active,
    ], $overrides));

    $tenant->save();

    return $tenant;
}

/**
 * Run the command with `--json` and hand back the exit code and the report.
 *
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: array<string, mixed>}
 */
function t6aRun(array $options = []): array
{
    $exit = Artisan::call('ots:tenant-orphans', array_merge(['--json' => true], $options));

    /** @var array<string, mixed> $report */
    $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    return [$exit, $report];
}

/**
 * The findings in a report that are about one tenant id, in report order.
 *
 * Everything else on the server is another test's leftover or another
 * developer's, and is deliberately not looked at.
 *
 * @param  array<string, mixed>  $report
 * @return list<string>
 */
function t6aFindingsFor(array $report, int $tenantId): array
{
    /** @var list<array<string, mixed>> $findings */
    $findings = $report['findings'] ?? [];

    $mine = [];

    foreach ($findings as $finding) {
        if (($finding['tenant_id'] ?? null) === $tenantId) {
            $mine[] = (string) $finding['finding'];
        }
    }

    return $mine;
}

/**
 * The findings in a report that name one database, whatever row they belong to.
 *
 * @param  array<string, mixed>  $report
 * @return list<string>
 */
function t6aFindingsForDatabase(array $report, string $database): array
{
    /** @var list<array<string, mixed>> $findings */
    $findings = $report['findings'] ?? [];

    $mine = [];

    foreach ($findings as $finding) {
        if (($finding['database'] ?? null) === $database) {
            $mine[] = (string) $finding['finding'];
        }
    }

    return $mine;
}

it('reports a row whose database and account are both absent, and repairs nothing', function (): void {
    t6aRequireAccountGrant();

    $id = t6aFreeTenantId(76_100_001);
    $tenant = t6aTenantRow($id);

    [$exit, $report] = t6aRun();

    expect($exit)->toBe(TenantOrphansCommand::FAILURE)
        ->and($report['accounts_checked'])->toBeTrue()
        ->and(t6aFindingsFor($report, $id))->toBe([
            OrphanReport::ROW_WITHOUT_DATABASE,
            OrphanReport::ROW_WITHOUT_ACCOUNT,
        ]);

    // Report-only: the row is exactly as it was, and no database was made for
    // it on the way past.
    $tenant->refresh();

    expect($tenant->state)->toBe(TenantState::Active)
        ->and($tenant->database)->toBe(t6aCommandNames()->database($id));

    $connection = DB::connection(app(ProvisioningConnection::class)->prepare());

    expect($connection->select(
        'select schema_name as name from information_schema.schemata where schema_name = ?',
        [$tenant->database],
    ))->toBe([]);
});

it('reports a suspended row with something missing as an incomplete creation', function (): void {
    $id = t6aFreeTenantId(76_100_002);
    t6aTenantRow($id, ['state' => TenantState::Suspended]);

    [$exit, $report] = t6aRun();

    expect($exit)->toBe(TenantOrphansCommand::FAILURE)
        ->and(t6aFindingsFor($report, $id))->toContain(OrphanReport::SUSPENDED_INCOMPLETE)
        ->and(t6aFindingsFor($report, $id))->toContain(OrphanReport::ROW_WITHOUT_DATABASE);
});

it('reports a row still carrying a creation placeholder', function (): void {
    $id = t6aFreeTenantId(76_100_003);
    t6aTenantRow($id, ['database' => TenantNames::placeholder()]);

    [, $report] = t6aRun();

    expect(t6aFindingsFor($report, $id))->toBe([OrphanReport::PLACEHOLDER_NAMES]);
});

it('reports a row whose names are not the ones its id derives', function (): void {
    $id = t6aFreeTenantId(76_100_004);
    $other = t6aFreeTenantId(76_100_005);

    t6aTenantRow($id, ['database' => t6aCommandNames()->database($other)]);

    [, $report] = t6aRun();

    expect(t6aFindingsFor($report, $id))->toBe([OrphanReport::NAME_MISMATCH]);
});

it('never names the practice name or the password, in either output', function (): void {
    $id = t6aFreeTenantId(76_100_006);
    $tenant = t6aTenantRow($id);

    Artisan::call('ots:tenant-orphans', ['--json' => true]);
    $json = Artisan::output();

    Artisan::call('ots:tenant-orphans');
    $table = Artisan::output();

    foreach ([$json, $table] as $output) {
        expect($output)->not->toContain('Orphan Practice')
            ->and($output)->not->toContain((string) $tenant->db_password);
    }

    // And the one thing it must name is there.
    expect($json)->toContain('orphan-'.$id);
});

it('leaves no tenant current', function (): void {
    t6aTenantRow(t6aFreeTenantId(76_100_007));

    t6aRun();

    expect(Tenant::current())->toBeNull();
});

it('reports the account axis as not checked when --skip-accounts is passed', function (): void {
    $id = t6aFreeTenantId(76_100_008);
    t6aTenantRow($id);

    [$exit, $report] = t6aRun(['--skip-accounts' => true]);

    expect($exit)->toBe(TenantOrphansCommand::FAILURE)
        ->and($report['accounts_checked'])->toBeFalse()
        ->and(t6aFindingsFor($report, $id))->toBe([OrphanReport::ROW_WITHOUT_DATABASE]);
});

it('exits 2 when the migration repository table is not configured', function (): void {
    config(['database.migrations' => null]);

    $exit = Artisan::call('ots:tenant-orphans');

    expect($exit)->toBe(TenantOrphansCommand::INCOMPLETE)
        ->and(Artisan::output())->toContain('database.migrations');
});

it('exits 2 and names --skip-accounts when the accounts cannot be read', function (): void {
    app()->instance(TenantObjectInventory::class, new T6aRefusingAccountInventory(
        static fn (): DatabaseManager => app(DatabaseManager::class),
        app(ProvisioningConnection::class),
    ));

    $exit = Artisan::call('ots:tenant-orphans');
    $output = Artisan::output();

    expect($exit)->toBe(TenantOrphansCommand::INCOMPLETE)
        ->and($output)->toContain(TenantOrphansCommand::ACCOUNT_GRANT)
        ->and($output)->toContain('--skip-accounts');
});

it('exits 2 when the server metadata cannot be read at all', function (): void {
    app()->instance(TenantObjectInventory::class, new T6aRefusingSchemaInventory(
        static fn (): DatabaseManager => app(DatabaseManager::class),
        app(ProvisioningConnection::class),
    ));

    $exit = Artisan::call('ots:tenant-orphans');

    expect($exit)->toBe(TenantOrphansCommand::INCOMPLETE)
        ->and(Artisan::output())->toContain(ProvisioningConnection::NAME);
});

it('reports a database that no row claims, using a row this test then removes', function (): void {
    // No database is created here either: the row is removed and the *absent*
    // database it named is not reported, which is the negative half of the
    // unclaimed-database finding. The positive half needs a real database and
    // lives in tests/Feature/TenantOrphansRealTest.php.
    $id = t6aFreeTenantId(76_100_009);
    $tenant = t6aTenantRow($id);
    $database = $tenant->database;

    $tenant->delete();

    [, $report] = t6aRun();

    expect(t6aFindingsForDatabase($report, $database))->toBe([]);
});

it('prints nothing from a driver exception, and still prints the configuration refusal', function (): void {
    // A PDOException is a RuntimeException, so the old `! instanceof
    // QueryException` test printed its message — and a driver message can carry
    // the host and the account name (AGENTS.md rules 11 and 12). The gate is an
    // exact-class test now: only a plain RuntimeException, which is what
    // ProvisioningConnection throws, reaches the terminal.
    app()->instance(TenantObjectInventory::class, new T6aLeakyDriverInventory(
        static fn (): DatabaseManager => app(DatabaseManager::class),
        app(ProvisioningConnection::class),
    ));

    $exit = Artisan::call('ots:tenant-orphans');
    $output = Artisan::output();

    expect($exit)->toBe(TenantOrphansCommand::INCOMPLETE)
        ->and($output)->not->toContain('db-77.internal.example')
        ->and($output)->not->toContain('ots_t_leaky_account')
        ->and($output)->not->toContain('Access denied')
        // Only the pointer to the log, and nothing from the exception.
        ->and($output)->toContain('application log');

    // The one message that is still printed: a sentence this framework wrote,
    // thrown as a plain RuntimeException.
    app()->instance(TenantObjectInventory::class, new T6aRefusedConfigurationInventory(
        static fn (): DatabaseManager => app(DatabaseManager::class),
        app(ProvisioningConnection::class),
    ));

    $exit = Artisan::call('ots:tenant-orphans');

    expect($exit)->toBe(TenantOrphansCommand::INCOMPLETE)
        ->and(Artisan::output())->toContain('Connection [provisioning] is not configured for this environment');
});

/**
 * An inventory whose schema read fails with a driver exception whose message
 * carries a host and an account name.
 *
 * A `PDOException` rather than a `QueryException`, which is the case the exact-
 * class gate exists for: both are `RuntimeException` subclasses, and neither
 * message may reach a terminal.
 */
final class T6aLeakyDriverInventory extends TenantObjectInventory
{
    /**
     * @return list<string>
     */
    public function schemas(): array
    {
        throw new PDOException(
            'SQLSTATE[HY000] [1045] Access denied for user \'ots_t_leaky_account\'@\'db-77.internal.example\'',
        );
    }
}

/**
 * An inventory whose schema read is refused the way `ProvisioningConnection`
 * refuses: a plain `RuntimeException` holding a sentence written for an
 * operator.
 */
final class T6aRefusedConfigurationInventory extends TenantObjectInventory
{
    /**
     * @return list<string>
     */
    public function schemas(): array
    {
        throw new RuntimeException('Connection [provisioning] is not configured for this environment');
    }
}

/**
 * An inventory whose account read is refused, as MySQL refuses it without the
 * grant. Substituted through the container exactly as the T6 failure tests
 * substitute a creation step.
 */
final class T6aRefusingAccountInventory extends TenantObjectInventory
{
    /**
     * @return array<string, int>
     */
    public function accounts(string $like): array
    {
        throw new QueryException(
            'provisioning',
            'select user as account, host as host from mysql.user where user like ?',
            [$like],
            new PDOException('SQLSTATE[42000]: SELECT command denied'),
        );
    }
}

/**
 * An inventory whose schema read is refused.
 */
final class T6aRefusingSchemaInventory extends TenantObjectInventory
{
    /**
     * @return list<string>
     */
    public function schemas(): array
    {
        throw new QueryException(
            'provisioning',
            'select schema_name as name from information_schema.schemata',
            [],
            new PDOException('SQLSTATE[42000]: SELECT command denied'),
        );
    }
}
