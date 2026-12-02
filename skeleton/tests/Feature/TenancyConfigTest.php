<?php

declare(strict_types=1);

use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Tenancy\TenancyServiceProvider;
use Spatie\Multitenancy\Models\Tenant;

/*
 * The tenancy configuration set in Phase 1 task T2.
 *
 * Two kinds of assertion live here. The first kind pins the values that keep
 * the two sides apart: both connections named, never the default, and the
 * tenant connection a template with no database and no credentials of its own
 * (AGENTS.md rule 5, decision 0003). The second kind pins the values that are
 * deliberately inert after T2 — no tenant finder, no switch-tenant task — so
 * that whoever turns one on has to change a test and read why it was off.
 */

it('names both sides of the tenancy explicitly', function (): void {
    expect(config('multitenancy.landlord_database_connection_name'))->toBe(LandlordMigrations::CONNECTION)
        ->and(config('multitenancy.tenant_database_connection_name'))->toBe(TenancyServiceProvider::CONNECTION)
        ->and(LandlordMigrations::CONNECTION)->not->toBe(TenancyServiceProvider::CONNECTION);
});

it('configures the tenant connection as a mysql template', function (): void {
    $connection = config('database.connections.'.TenancyServiceProvider::CONNECTION);

    expect($connection)->toBeArray()
        ->and($connection['driver'])->toBe('mysql')
        ->and($connection['strict'])->toBeTrue();
});

it('holds no tenant database name and no tenant credentials in configuration', function (string $key): void {
    // Each tenant has its own database and its own MySQL user, which come from
    // the tenant row through the switch-tenant task. A value here would be a
    // shared fallback that hides a missing tenant.
    expect(config('database.connections.'.TenancyServiceProvider::CONNECTION.'.'.$key))->toBe('');
})->with(['database', 'username', 'password']);

it('takes no tenant credentials from the environment', function (string $variable): void {
    expect(env($variable))->toBeNull();
})->with(['DB_TENANT_DATABASE', 'DB_TENANT_USERNAME', 'DB_TENANT_PASSWORD']);

it('resolves no tenant until the subdomain finder lands', function (): void {
    expect(config('multitenancy.tenant_finder'))->toBeNull();
});

it('switches nothing until the switch-tenant tasks land with their isolation tests', function (): void {
    expect(config('multitenancy.switch_tenant_tasks'))->toBe([]);
});

it('makes queued jobs tenant aware by default', function (): void {
    expect(config('multitenancy.queues_are_tenant_aware_by_default'))->toBeTrue()
        ->and(config('multitenancy.tenant_aware_jobs'))->toBe([])
        ->and(config('multitenancy.not_tenant_aware_jobs'))->toBe([]);
});

it('still points at the package tenant model until the tenants table exists', function (): void {
    // Phase 1 deliverable 1 replaces this with the OTS landlord model.
    expect(config('multitenancy.tenant_model'))->toBe(Tenant::class);
});
