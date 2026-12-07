<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use Tests\Isolation\CreatesIsolatedTenants;
use Tests\Support\RefreshesLandlordDatabase;
use Tests\Support\TenantMigrationFixture;
use Tests\Support\UsesFixtureTenantMigrations;

/*
 * Migrating one tenant never touches another (AGENTS.md rule 9, Phase 1 task
 * T3a).
 *
 * The isolation statement for a command that writes schema: a run named at
 * tenant A changes A's database and leaves B's exactly as it was, including B's
 * own migration history. Both directions are asserted in one test, because a
 * test that only ever migrated the first tenant could pass on ordering luck.
 *
 * The surface is {@see Tests\Isolation\IsolationSurface::Database}, which the
 * matrix already covers through `TenantRowsIsolationCase`, so this is a test
 * of this command rather than a new entry in `IsolationRegistry`: the registry
 * says which *resources* follow a tenant, and the database already does.
 *
 * One tenant set, two empty databases left behind. See
 * tests/Feature/MigrateTenantsTest.php for why that is the budget.
 */

uses(RefreshesLandlordDatabase::class, CreatesIsolatedTenants::class, UsesFixtureTenantMigrations::class);

afterEach(function (): void {
    $this->restoreDatabasePath();
    $this->cleanUpIsolatedTenants();
});

/**
 * What one tenant's own database holds, read as that tenant: whether the
 * fixture table is there, and how many rows its migration history has for the
 * fixture migration.
 *
 * @return array{table: bool, recorded: int}
 */
function t3aSchemaStateOf(Tenant $tenant): array
{
    $tenant->makeCurrent();

    try {
        return [
            'table' => Schema::connection(TenantConnection::NAME)->hasTable(TenantMigrationFixture::TABLE),
            'recorded' => DB::connection(TenantConnection::NAME)
                ->table('migrations')
                ->where('migration', TenantMigrationFixture::MIGRATION)
                ->count(),
        ];
    } finally {
        $tenant->forget();
    }
}

it('migrates only the tenant it was given, in either direction', function (): void {
    [$first, $second] = $this->createIsolatedTenants(2);

    $this->useFixtureTenantMigrations();

    // --- One tenant, named by subdomain ------------------------------------
    $exitCode = Artisan::call('ots:migrate-tenants', [
        '--force' => true,
        '--tenant' => [$first->subdomain],
    ]);

    expect($exitCode)->toBe(0)
        ->and(Tenant::checkCurrent())->toBeFalse()
        ->and(t3aSchemaStateOf($first))->toBe(['table' => true, 'recorded' => 1])
        // The other tenant's database and its migration history are untouched.
        ->and(t3aSchemaStateOf($second))->toBe(['table' => false, 'recorded' => 0])
        ->and($this->tablesIn($second->database))->not->toContain(TenantMigrationFixture::TABLE);

    // --- The other tenant, named by id ------------------------------------
    $exitCode = Artisan::call('ots:migrate-tenants', [
        '--force' => true,
        '--tenant' => [(string) $second->id],
    ]);

    expect($exitCode)->toBe(0)
        ->and(Tenant::checkCurrent())->toBeFalse()
        ->and(t3aSchemaStateOf($second))->toBe(['table' => true, 'recorded' => 1])
        // And the first tenant did not get the migration a second time.
        ->and(t3aSchemaStateOf($first))->toBe(['table' => true, 'recorded' => 1]);
});
