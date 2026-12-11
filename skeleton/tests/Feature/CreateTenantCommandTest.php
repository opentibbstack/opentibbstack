<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use OpenTibbStack\Core\Console\CreateTenantCommand;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Tests\Support\CreatesTenantsForReal;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * The operator's way in to tenant creation (Phase 1 deliverable 4, task T6).
 *
 * CreateTenantTest covers what creating a tenant does. This file covers the
 * conversation: that the practice name is prompted for rather than passed as an
 * argument, that the command refuses when it cannot prompt, and that a run never
 * leaves a tenant current.
 */

uses(RefreshesLandlordDatabase::class, CreatesTenantsForReal::class);

beforeEach(function (): void {
    $this->prepareRealTenantCreation();
});

afterEach(function (): void {
    $this->cleanUpRealTenants();
});

it('is registered', function (): void {
    expect(array_keys(Artisan::all()))->toContain('ots:create-tenant');
});

it('creates a tenant from a prompted practice name', function (): void {
    $this->artisan('ots:create-tenant', ['subdomain' => 'Commanded'])
        ->expectsOutputToContain('Subdomain: commanded')
        ->expectsQuestion('Practice name', 'Commanded Family Practice')
        ->expectsOutputToContain('created and active at [commanded]')
        ->assertExitCode(CreateTenantCommand::SUCCESS);

    $tenant = Tenant::query()->sole();

    expect($tenant->getAttribute('subdomain'))->toBe('commanded')
        ->and($tenant->getAttribute('state'))->toBe(TenantState::Active)
        ->and($tenant->getAttribute('database'))->toBe($this->expectedDatabase())
        ->and(Tenant::current())->toBeNull();
});

it('refuses to run without an interactive terminal', function (): void {
    $this->artisan('ots:create-tenant', ['subdomain' => 'silent', '--no-interaction' => true])
        ->expectsOutputToContain('needs an interactive terminal')
        ->assertExitCode(CreateTenantCommand::FAILURE);

    expect(Tenant::query()->count())->toBe(0)
        ->and($this->databaseExists($this->expectedDatabase()))->toBeFalse();
});

it('does not tell the reader to call a class App code cannot reach', function (): void {
    // The refusal used to end "Automation uses OpenTibbStack\Core\Tenancy\CreateTenant
    // instead", which is false for App\* code: CreateTenant is a core internal
    // and CoreInternal is unreachable from every App layer (decision 0014
    // section 4). Task T12 corrected the wording, and this is what holds it.
    $this->artisan('ots:create-tenant', ['subdomain' => 'silent', '--no-interaction' => true])
        ->expectsOutputToContain('App code cannot')
        ->expectsOutputToContain('decision 0014')
        ->assertExitCode(CreateTenantCommand::FAILURE);
});

it('reports a reserved subdomain and creates nothing', function (): void {
    $this->artisan('ots:create-tenant', ['subdomain' => 'api'])
        ->expectsQuestion('Practice name', 'Reserved Practice')
        ->expectsOutputToContain('reserved')
        ->assertExitCode(CreateTenantCommand::FAILURE);

    expect(Tenant::query()->count())->toBe(0)
        ->and($this->databaseExists($this->expectedDatabase()))->toBeFalse();
});

it('reports a failed creation and leaves no tenant current', function (): void {
    // The database name the command will ask for is already taken, which is the
    // one failure a test can provoke from MySQL itself before anything else
    // happens.
    $this->occupyDatabase($this->expectedDatabase());

    $this->artisan('ots:create-tenant', ['subdomain' => 'occupied-by-hand'])
        ->expectsQuestion('Practice name', 'Occupied Practice')
        ->expectsOutputToContain('choose a different subdomain')
        ->assertExitCode(CreateTenantCommand::FAILURE);

    expect(Tenant::query()->sole()->getAttribute('state'))->toBe(TenantState::Suspended)
        ->and(Tenant::current())->toBeNull();
});
