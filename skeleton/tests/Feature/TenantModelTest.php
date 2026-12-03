<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Spatie\Multitenancy\Contracts\IsTenant;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * The OTS landlord tenant model (Phase 1 task T3).
 *
 * The test this file exists for is "stores the database password encrypted":
 * the value written to the column must not be the password, and must still be
 * the password once read back through the cast.
 */

uses(RefreshesLandlordDatabase::class);

/**
 * The password used throughout. Development data is fake; this is not a
 * credential for anything.
 */
const TENANT_PASSWORD = 'tenant-db-password-ddc3a1';

/**
 * Save a tenant the way the creation command (task T6) will: the identifiers
 * and the state are assigned explicitly, because they are not mass assignable.
 */
function makeTenant(string $subdomain = 'demo', string $suffix = '1'): Tenant
{
    $tenant = new Tenant;

    $tenant->forceFill([
        'name' => 'Demo Practice',
        'subdomain' => $subdomain,
        'database' => 'ots_t_'.$suffix,
        'db_username' => 'ots_t_'.$suffix,
        'db_password' => TENANT_PASSWORD,
        'state' => TenantState::Active,
    ])->save();

    return $tenant;
}

/**
 * The raw column value, read without Eloquent and therefore without the cast.
 */
function rawPassword(Tenant $tenant): string
{
    $value = DB::connection(LandlordMigrations::CONNECTION)
        ->table('tenants')
        ->where('id', $tenant->getKey())
        ->value('db_password');

    return is_string($value) ? $value : '';
}

it('lives on the landlord connection and the tenants table', function (): void {
    // AGENTS.md rules 5 and 6: this model never follows the default connection
    // and never follows whichever tenant is current.
    $tenant = new Tenant;

    expect($tenant->getConnectionName())->toBe(LandlordMigrations::CONNECTION)
        ->and($tenant->getTable())->toBe('tenants');
});

it('stores the database password encrypted, not as the plaintext', function (): void {
    $tenant = makeTenant();

    $raw = rawPassword($tenant);

    expect($raw)->not->toBe(TENANT_PASSWORD)
        ->and($raw)->not->toContain(TENANT_PASSWORD)
        ->and(Crypt::decryptString($raw))->toBe(TENANT_PASSWORD);
});

it('reads the password back through the cast', function (): void {
    $tenant = makeTenant();

    expect($tenant->db_password)->toBe(TENANT_PASSWORD)
        ->and(Tenant::query()->findOrFail($tenant->getKey())->db_password)->toBe(TENANT_PASSWORD);
});

it('stores the same password as different ciphertext for two tenants', function (): void {
    // A shared IV would make the column leak equality: anyone reading the
    // landlord database could see which tenants share a password.
    $first = rawPassword(makeTenant());
    $second = rawPassword(makeTenant('other', '2'));

    expect($first)->not->toBe($second);
});

it('keeps the password out of the array and JSON forms of the model', function (): void {
    $tenant = makeTenant();

    expect($tenant->toArray())->not->toHaveKey('db_password')
        ->and($tenant->toJson())->not->toContain(TENANT_PASSWORD)
        ->and(json_encode($tenant, JSON_THROW_ON_ERROR))->not->toContain(TENANT_PASSWORD);
});

it('reads the state as a TenantState', function (): void {
    $tenant = makeTenant();

    expect($tenant->state)->toBe(TenantState::Active)
        ->and(Tenant::query()->findOrFail($tenant->getKey())->state)->toBe(TenantState::Active);

    expect(DB::connection(LandlordMigrations::CONNECTION)->table('tenants')
        ->where('id', $tenant->getKey())
        ->value('state'))->toBe('active');
});

it('reports its own database name to the tenancy package', function (): void {
    // spatie/laravel-multitenancy asks the model for this, and it is the only
    // place a tenant database name comes from (AGENTS.md rule 5).
    $tenant = makeTenant();

    expect($tenant->getDatabaseName())->toBe('ots_t_1');
});

it('is the model the tenancy package resolves', function (): void {
    expect(app(IsTenant::class))->toBeInstanceOf(Tenant::class);
});

it('refuses to mass assign anything but the name and the subdomain', function (string $attribute, mixed $value): void {
    // AGENTS.md rule 17: the database, its MySQL user, that user's password and
    // the lifecycle state are never taken from input. The creation command
    // (task T6) and the state commands (task T11) assign them explicitly.
    $tenant = new Tenant;

    $tenant->fill(['name' => 'Demo Practice', 'subdomain' => 'demo', $attribute => $value]);

    expect($tenant->getAttributes())->not->toHaveKey($attribute)
        ->and($tenant->name)->toBe('Demo Practice')
        ->and($tenant->subdomain)->toBe('demo');
})->with([
    ['database', 'ots_t_99'],
    ['db_username', 'ots_t_99'],
    ['db_password', 'whatever'],
    ['state', 'active'],
]);

it('writes no tenant row without a state', function (): void {
    // The column has no default, so a tenant created without one fails loudly
    // instead of becoming active.
    $tenant = new Tenant;

    $tenant->forceFill([
        'name' => 'Demo Practice',
        'subdomain' => 'demo',
        'database' => 'ots_t_1',
        'db_username' => 'ots_t_1',
        'db_password' => TENANT_PASSWORD,
    ]);

    expect(fn () => $tenant->save())->toThrow(QueryException::class);
});
