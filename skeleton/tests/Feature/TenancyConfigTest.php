<?php

declare(strict_types=1);

use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenancyServiceProvider;
use Pdo\Mysql;
use Spatie\Multitenancy\Contracts\IsTenant;

/*
 * The tenancy configuration set in Phase 1 tasks T2 and T3.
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

it('turns multi-statement execution off on both connections', function (string $connection): void {
    // A connect-time flag, so it has to be in the options rather than set
    // later. With it off, a second statement cannot travel in one string at
    // all: the statement policy's own separator rule (AGENTS.md rule 20) is
    // then the second of two walls rather than the only one. Proved end to end
    // in tests/Feature/StatementPolicyConnectionTest.php.
    $options = config('database.connections.'.$connection.'.options');

    expect($options)->toBeArray()
        ->and($options)->toHaveKey(Mysql::ATTR_MULTI_STATEMENTS)
        ->and($options[Mysql::ATTR_MULTI_STATEMENTS])->toBeFalse();
})->with([LandlordMigrations::CONNECTION, TenancyServiceProvider::CONNECTION]);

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

it('points at the OTS landlord tenant model', function (): void {
    // Spatie's own model carries no casts, so it would hand the switch-tenant
    // task the encrypted password as the password. TenancyServiceProvider
    // refuses to boot on anything but this model or a subclass of it; that
    // assertion is proved in TenancyServiceProviderTest.
    expect(config('multitenancy.tenant_model'))->toBe(Tenant::class)
        ->and(app(IsTenant::class))->toBeInstanceOf(Tenant::class);
});

it('matches a tenant on the command line by id and subdomain only', function (): void {
    // Everything else is a credential, infrastructure, or a status word that
    // would select many tenants at once.
    expect(config('multitenancy.tenant_artisan_search_fields'))->toBe(['id', 'subdomain']);
});
