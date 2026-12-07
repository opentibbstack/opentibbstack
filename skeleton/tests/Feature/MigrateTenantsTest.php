<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Console\MigrateTenantsCommand;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use Tests\Isolation\CreatesIsolatedTenants;
use Tests\Support\RefreshesLandlordDatabase;
use Tests\Support\TenantMigrationFixture;
use Tests\Support\UsesFixtureTenantMigrations;

/*
 * ots:migrate-tenants against real tenant databases (Phase 1 task T3a).
 *
 * This file is the half that cannot be faked: a real migration, run through the
 * real path, inside each tenant's own database, as that tenant's own MySQL
 * account. Everything about *which* tenants are selected, what is audited and
 * what is left current is in tests/Feature/MigrateTenantsSelectionTest.php,
 * which needs no tenant database at all.
 *
 * **Each tenant set costs two empty databases that nothing can drop.**
 * `DROP DATABASE` is refused on every guarded connection under every bypass
 * purpose (task T-A1) and no code path deletes a tenant database (decision
 * 0008). So each test here builds exactly one set of two tenants and asserts
 * everything it can about that set in one go: the run and the re-run are one
 * test, not two. `skeleton/README.md` carries the SQL to list and drop the
 * leftovers, and `scripts/clean-test-databases.ps1` does it.
 *
 * The tenants are built *before* the fixture database path is swapped in. A
 * tenant created with the fixture path active would come out of CreateTenant
 * already holding the fixture migration, and the command under test would have
 * nothing pending.
 */

uses(RefreshesLandlordDatabase::class, CreatesIsolatedTenants::class, UsesFixtureTenantMigrations::class);

afterEach(function (): void {
    $this->restoreDatabasePath();
    $this->cleanUpIsolatedTenants();
});

/**
 * Whether one tenant's own database holds the fixture table, read as that
 * tenant.
 */
function t3aHasProbeTable(Tenant $tenant): bool
{
    $tenant->makeCurrent();

    try {
        return Schema::connection(TenantConnection::NAME)->hasTable(TenantMigrationFixture::TABLE);
    } finally {
        $tenant->forget();
    }
}

/**
 * Whether one tenant's own `migrations` table records the fixture migration,
 * read as that tenant.
 */
function t3aRecordedTheMigration(Tenant $tenant): bool
{
    $tenant->makeCurrent();

    try {
        return DB::connection(TenantConnection::NAME)
            ->table('migrations')
            ->where('migration', TenantMigrationFixture::MIGRATION)
            ->exists();
    } finally {
        $tenant->forget();
    }
}

it('migrates every tenant, records it once, and reports nothing pending on a re-run', function (): void {
    [$first, $second] = $this->createIsolatedTenants(2);

    // Both tenants came out of creation with an empty tenant migration folder,
    // so neither has the fixture table yet. Asserted rather than assumed: a
    // false pass here would make everything below meaningless.
    expect(t3aHasProbeTable($first))->toBeFalse()
        ->and(t3aHasProbeTable($second))->toBeFalse();

    $baseline = $this->landlordAuditBaseline;

    $this->useFixtureTenantMigrations();

    $exitCode = Artisan::call('ots:migrate-tenants', ['--force' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain(MigrateTenantsCommand::OUTCOME_MIGRATED)
        ->and(Tenant::checkCurrent())->toBeFalse();

    foreach ([$first, $second] as $tenant) {
        expect(t3aHasProbeTable($tenant))->toBeTrue()
            ->and(t3aRecordedTheMigration($tenant))->toBeTrue();
    }

    // One audit entry per tenant that changed, naming the tenant by id.
    $entries = AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();

    $migrated = array_values(array_filter(
        $entries,
        static fn (AuditEntry $entry): bool => $entry->action === MigrateTenantsCommand::AUDIT_ACTION_MIGRATED,
    ));

    expect($migrated)->toHaveCount(2)
        ->and($migrated[0]->tenant_id)->toBe($first->id)
        ->and($migrated[0]->context)->toBe(['migrations' => 1, 'step' => false])
        ->and($migrated[1]->tenant_id)->toBe($second->id);

    // Decision 0015: no practice name in the command's output.
    expect($output)->not->toContain($first->name)
        ->and($output)->not->toContain($second->name);

    // The re-run: resumable, because each tenant's own migrations table says
    // what it already has.
    $afterFirstRun = (int) AuditEntry::query()->max('id');

    $reRunExitCode = Artisan::call('ots:migrate-tenants', ['--force' => true]);

    expect($reRunExitCode)->toBe(0)
        ->and(Artisan::output())->toContain(MigrateTenantsCommand::OUTCOME_UP_TO_DATE)
        ->and(AuditEntry::query()->where('id', '>', $afterFirstRun)->count())->toBe(0)
        ->and(Tenant::checkCurrent())->toBeFalse();
});

it('reports a tenant whose MySQL account is gone as unreachable, repairs nothing, and migrates the rest', function (): void {
    [$broken, $healthy] = $this->createIsolatedTenants(2);

    $brokenDatabase = $broken->database;
    $brokenAccount = $broken->db_username;

    // A creation that failed from the account step onward leaves exactly this:
    // a suspended row, a database, and no account. The row's state is left
    // alone here so the tenant is still selected by default, which is what puts
    // the probe in front of the migration.
    $this->provisioning()->statement("DROP USER IF EXISTS '{$brokenAccount}'@'%'");

    $this->useFixtureTenantMigrations();

    $exitCode = Artisan::call('ots:migrate-tenants', ['--force' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain(MigrateTenantsCommand::OUTCOME_UNREACHABLE)
        ->and($output)->toContain('Nothing was created, dropped or repaired.')
        // The driver's own refusal never reaches the operator: a QueryException
        // carries the statement and its bindings (AGENTS.md rules 11 and 12).
        ->and($output)->not->toContain('Access denied')
        ->and($output)->not->toContain($broken->name);

    // Nothing was repaired: the database is still there and still empty, and no
    // account was recreated. Read through the provisioning connection, because
    // the tenant's own account is the thing that no longer exists.
    expect($this->databaseExists($brokenDatabase))->toBeTrue()
        ->and($this->tablesIn($brokenDatabase))->not->toContain(TenantMigrationFixture::TABLE)
        ->and($this->accountExists($brokenAccount))->toBeFalse();

    // The healthy tenant was migrated anyway, which is the whole reason the run
    // continues past a failure.
    expect(t3aHasProbeTable($healthy))->toBeTrue()
        ->and(Tenant::checkCurrent())->toBeFalse();
});
