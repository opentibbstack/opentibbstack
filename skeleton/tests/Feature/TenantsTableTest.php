<?php

declare(strict_types=1);

use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\TenantState;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * The shape of the landlord `tenants` table (Phase 1 task T3).
 *
 * The assertions here are about the schema, not the model: a constraint the
 * database enforces holds for a hand-written row, a seeder and a future
 * procedural page, and a constraint only the model enforces does not.
 */

uses(RefreshesLandlordDatabase::class);

/**
 * One complete row, as the creation command (task T6) will write it.
 *
 * @return array<string, string>
 */
function tenantRow(string $subdomain = 'demo', string $suffix = '1'): array
{
    return [
        'name' => 'Demo Practice',
        'subdomain' => $subdomain,
        'database' => 'ots_t_'.$suffix,
        'db_username' => 'ots_t_'.$suffix,
        'db_password' => 'not-the-real-password',
        'state' => TenantState::Active->value,
        'created_at' => now(),
        'updated_at' => now(),
    ];
}

function tenantsTable(): Builder
{
    return DB::connection(LandlordMigrations::CONNECTION)->table('tenants');
}

it('creates the tenants table on the landlord connection', function (): void {
    expect(Schema::connection(LandlordMigrations::CONNECTION)->hasTable('tenants'))->toBeTrue();
});

it('builds every column the tenancy needs, and no others', function (): void {
    $columns = array_column(
        Schema::connection(LandlordMigrations::CONNECTION)->getColumns('tenants'),
        'type_name',
        'name',
    );

    expect($columns)->toBe([
        'id' => 'bigint',
        'name' => 'varchar',
        'subdomain' => 'varchar',
        'database' => 'varchar',
        'db_username' => 'varchar',
        'db_password' => 'text',
        'state' => 'varchar',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ]);
});

it('has no key-reference column yet', function (): void {
    // Phase 1 deliverable 1 in MASTERPLAN.md lists one. The key hierarchy and
    // its versioning are Phase 3 deliverable 1, so the column is added by a new
    // Phase 3 migration rather than guessed at now (AGENTS.md rule 23). This
    // test records the omission on purpose: whoever adds the column changes it.
    $columns = array_column(
        Schema::connection(LandlordMigrations::CONNECTION)->getColumns('tenants'),
        'name',
    );

    expect($columns)->not->toContain('key_reference');
});

it('requires a value in every column but the timestamps', function (): void {
    $nullable = array_keys(array_filter(array_column(
        Schema::connection(LandlordMigrations::CONNECTION)->getColumns('tenants'),
        'nullable',
        'name',
    )));

    expect($nullable)->toBe(['created_at', 'updated_at']);
});

it('refuses a second tenant on the same subdomain, database or MySQL user', function (string $column): void {
    // Each of these shared between two tenants is an isolation break, so the
    // database refuses it rather than trusting the creation command to be the
    // only writer.
    tenantsTable()->insert(tenantRow());

    $second = tenantRow('other', '2');
    $second[$column] = tenantRow()[$column];

    expect(fn () => tenantsTable()->insert($second))->toThrow(QueryException::class);
})->with(['subdomain', 'database', 'db_username']);

it('allows two tenants that share only a name', function (): void {
    // Two practices can be called the same thing. Only the identifiers are
    // unique.
    tenantsTable()->insert(tenantRow());
    tenantsTable()->insert(tenantRow('other', '2'));

    expect(tenantsTable()->where('name', 'Demo Practice')->count())->toBe(2);
});

it('gives the state column no default, so a half-built tenant cannot land as active', function (): void {
    $row = tenantRow();
    unset($row['state']);

    expect(fn () => tenantsTable()->insert($row))->toThrow(QueryException::class);
});

it('indexes the state column without making it unique', function (): void {
    // Running code for every active tenant is one indexed read, and many
    // tenants share a state.
    $index = collect(Schema::connection(LandlordMigrations::CONNECTION)->getIndexes('tenants'))
        ->firstWhere('columns', ['state']);

    expect($index)->not->toBeNull()
        ->and($index['unique'])->toBeFalse()
        ->and($index['primary'])->toBeFalse();
});

it('keeps the subdomain inside one DNS label', function (): void {
    $row = tenantRow(str_repeat('a', 64));

    expect(fn () => tenantsTable()->insert($row))->toThrow(QueryException::class);
});

it('keeps the database name and the MySQL user inside the limits MySQL itself has', function (string $column, int $limit): void {
    // A MySQL identifier is at most 64 characters and an account name at most
    // 32. A column wider than that would accept a value the server then refuses
    // when the creation command uses it.
    $row = tenantRow();
    $row[$column] = str_repeat('a', $limit + 1);

    expect(fn () => tenantsTable()->insert($row))->toThrow(QueryException::class);
})->with([
    ['database', 64],
    ['db_username', 32],
]);
