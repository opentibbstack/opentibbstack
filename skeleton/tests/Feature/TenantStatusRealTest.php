<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use OpenTibbStack\Core\Console\TenantStatusCommand;
use OpenTibbStack\Core\Database\TenantDatabaseProvisioner;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantStatusRow;
use Tests\Isolation\CreatesIsolatedTenants;
use Tests\Support\RefreshesLandlordDatabase;
use Tests\Support\UsesFixtureTenantMigrations;

/*
 * `ots:tenant-status` against real tenant databases (Phase 1 task T12).
 *
 * The half that cannot be faked: the schema axis reads each tenant's own
 * migration repository, inside that tenant's own database, as that tenant's own
 * MySQL account. The wiring and the refusals are in
 * `tests/Feature/TenantStatusCommandTest.php`, and the classifier is pinned
 * without a database in `packages/core/tests/Unit/TenantStatusReportTest.php`.
 *
 * **Each tenant set costs two databases**, which from task T9b the harness drops
 * at teardown. The tenants are built before the fixture database path is swapped
 * in, for the reason `MigrateTenantsTest` gives: a tenant created with the
 * fixture path active comes out already holding the fixture migration, and there
 * would be nothing pending to report.
 *
 * Every exit code asserted here is from a run narrowed with `--tenant`, which
 * answers for the tenants it was given. A whole-platform run on a development
 * server also reports leftovers from earlier runs, and that count is a property
 * of the machine rather than of this test.
 *
 * ## Tenant isolation (AGENTS.md rule 9)
 *
 * The two tenants are put in different schema states and each is asserted to be
 * reported from its own database: tenant A behind by one and tenant B current,
 * from one run. A report that read one tenant's repository for another would
 * have to give them the same answer.
 */

uses(RefreshesLandlordDatabase::class, CreatesIsolatedTenants::class, UsesFixtureTenantMigrations::class);

afterEach(function (): void {
    $this->restoreDatabasePath();
    $this->cleanUpIsolatedTenants();
});

/**
 * Run the command for named tenants and hand back the exit code and the report.
 *
 * @param  list<Tenant>  $tenants
 * @return array{0: int, 1: array<string, mixed>}
 */
function t12RealRun(array $tenants): array
{
    $named = array_map(static fn (Tenant $tenant): string => (string) $tenant->id, $tenants);

    $exit = Artisan::call('ots:tenant-status', ['--tenant' => $named, '--json' => true]);

    /** @var array<string, mixed> $report */
    $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    return [$exit, $report];
}

/**
 * One tenant's line, by id.
 *
 * @param  array<string, mixed>  $report
 * @return array<string, mixed>
 */
function t12RealLine(array $report, Tenant $tenant): array
{
    /** @var list<array<string, mixed>> $tenants */
    $tenants = $report['tenants'] ?? [];

    foreach ($tenants as $line) {
        if (($line['id'] ?? null) === $tenant->id) {
            return $line;
        }
    }

    test()->fail(sprintf('The report holds no line for tenant [%d].', $tenant->id));

    return [];
}

it('reports a freshly created tenant as current, with nothing pending', function (): void {
    [$tenant] = $this->createIsolatedTenants();

    // No fixture path: what this tenant holds is what CreateTenant ran, which is
    // the migration repository and nothing else, because the tenant migration
    // folder is empty in Phase 1.
    [$exit, $report] = t12RealRun([$tenant]);

    $line = t12RealLine($report, $tenant);

    expect($line['schema'])->toBe(TenantStatusRow::SCHEMA_CURRENT)
        ->and($line['pending'])->toBe(0)
        ->and($line['findings'])->toBe([])
        ->and($report['schema_checked'])->toBeTrue()
        ->and($exit)->toBe(TenantStatusCommand::SUCCESS);
});

it('reports each tenant from its own database, behind and current in one run', function (): void {
    [$behind, $current] = $this->createIsolatedTenants();

    // One real tenant migration, pending for both tenants until one of them runs
    // it. Swapped in after both were created.
    $this->useFixtureTenantMigrations();

    expect(Artisan::call('ots:migrate-tenants', [
        '--tenant' => [(string) $current->id],
        '--force' => true,
    ]))->toBe(0);

    [$exit, $report] = t12RealRun([$behind, $current]);

    // The isolation assertion: one run, two different answers, each read from
    // the tenant's own migration repository as that tenant's own account.
    expect(t12RealLine($report, $behind)['schema'])->toBe(TenantStatusRow::SCHEMA_BEHIND)
        ->and(t12RealLine($report, $behind)['pending'])->toBe(1)
        ->and(t12RealLine($report, $current)['schema'])->toBe(TenantStatusRow::SCHEMA_CURRENT)
        ->and(t12RealLine($report, $current)['pending'])->toBe(0)
        ->and($exit)->toBe(TenantStatusCommand::FAILURE);

    // And nothing was migrated by the report: the tenant left behind is still
    // behind.
    [, $again] = t12RealRun([$behind]);

    expect(t12RealLine($again, $behind)['pending'])->toBe(1);
});

it('reports a tenant it cannot reach as unreachable, and still reports the rest', function (): void {
    [$broken, $healthy] = $this->createIsolatedTenants();

    // The account is what the tenant connection authenticates as, so dropping it
    // makes that one tenant unreachable immediately — no connect timeout is
    // waited on, because MySQL refuses the login.
    app(TenantDatabaseProvisioner::class)->dropAccount((string) $broken->getAttribute('db_username'));

    [$exit, $report] = t12RealRun([$broken, $healthy]);

    expect(t12RealLine($report, $broken)['schema'])->toBe(TenantStatusRow::SCHEMA_UNREACHABLE)
        // The run carried on: one practice's broken account does not hide the
        // state of another practice.
        ->and(t12RealLine($report, $healthy)['schema'])->toBe(TenantStatusRow::SCHEMA_CURRENT)
        ->and($exit)->toBe(TenantStatusCommand::FAILURE);

    // The tenant row is untouched: nothing is repaired and nothing is written.
    expect(Tenant::query()->find($broken->id)?->state)->toBe($broken->state)
        ->and(Tenant::current())->toBeNull();
});

it('never prints the practice name, the database name or the MySQL account', function (): void {
    [$tenant] = $this->createIsolatedTenants();

    Artisan::call('ots:tenant-status', ['--tenant' => [(string) $tenant->id]]);

    $output = Artisan::output();

    expect($output)->not->toContain((string) $tenant->name)
        ->and($output)->not->toContain((string) $tenant->getAttribute('database'))
        ->and($output)->not->toContain((string) $tenant->getAttribute('db_username'))
        ->and($output)->not->toContain((string) $tenant->getAttribute('db_password'))
        ->and($output)->toContain((string) $tenant->subdomain);
});
