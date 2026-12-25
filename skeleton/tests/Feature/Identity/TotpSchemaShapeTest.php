<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Identity\TotpFactor;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\MigratesLandlordOnce;

/*
 * The shape of the second-factor table (Phase 2 deliverable 5, decisions 0016
 * and 0020, task T12).
 *
 * These tests read the schema and write nothing, which is what
 * {@see MigratesLandlordOnce} is for: the landlord schema is built once for the
 * whole process and these add nothing to the bill. A test that writes a row
 * belongs in one of the other T12 files.
 */

uses(MigratesLandlordOnce::class);

it('creates the identity_totp table on the landlord connection', function (): void {
    expect(Schema::connection(LandlordMigrations::CONNECTION)->hasTable(TotpFactor::TABLE))->toBeTrue();
});

it('builds every column a factor needs, and no others', function (): void {
    // The absences are the point as much as the presences. There is no recovery
    // code column (task T14), no disabled_at, no failed-attempt counter (task
    // T18) and no "last used at" — the last is `last_step` multiplied by the
    // period, which is the same fact stored once. Each belongs to a later task
    // and arrives in its own migration (AGENTS.md rules 1 and 23), so whoever
    // adds one changes this list and has to say why.
    $types = array_column(
        Schema::connection(LandlordMigrations::CONNECTION)->getColumns(TotpFactor::TABLE),
        'type_name',
        'name',
    );

    expect($types)->toBe([
        'id' => 'bigint',
        'identity_id' => 'bigint',
        // text, not varchar: the encrypter's payload is base64 of a JSON
        // envelope and is comfortably longer than the 32-character plaintext,
        // and this column is never indexed.
        'secret' => 'text',
        'key_ref' => 'char',
        'confirmed_at' => 'timestamp',
        'last_step' => 'bigint',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ]);
});

it('indexes the identity once and nothing else, ever', function (): void {
    // AGENTS.md rule 13 forbids an index that reveals a stored value, and
    // decision 0020 says there is no index on `secret` now or later. Nothing in
    // Phase 2 queries by `confirmed_at` or `last_step` either, and a few rows per
    // practice give no selectivity. The only index is the unique one over a
    // record id.
    $indexes = collect(Schema::connection(LandlordMigrations::CONNECTION)->getIndexes(TotpFactor::TABLE))
        ->mapWithKeys(static fn (array $index): array => [implode(',', $index['columns']) => $index]);

    expect($indexes->keys()->sort()->values()->all())->toBe(['id', 'identity_id'])
        ->and($indexes['identity_id']['unique'])->toBeTrue()
        ->and($indexes['identity_id']['primary'])->toBeFalse();
});

it('restricts the identity foreign key on update and on delete', function (): void {
    // Task T12 ships no delete path for either side, so the rule is a statement
    // about a path that does not exist yet and it fails closed: a later task that
    // removes an identity has to deal with its factors explicitly rather than
    // discovering that a cascade quietly removed a credential.
    $keys = Schema::connection(LandlordMigrations::CONNECTION)->getForeignKeys(TotpFactor::TABLE);

    expect($keys)->toHaveCount(1)
        ->and($keys[0]['columns'])->toBe(['identity_id'])
        ->and($keys[0]['foreign_table'])->toBe(Identity::TABLE)
        ->and($keys[0]['foreign_columns'])->toBe(['id'])
        ->and($keys[0]['on_update'])->toBe('restrict')
        ->and($keys[0]['on_delete'])->toBe('restrict');
});

it('makes every column a row starts without nullable, and the rest not', function (): void {
    $nullable = array_column(
        Schema::connection(LandlordMigrations::CONNECTION)->getColumns(TotpFactor::TABLE),
        'nullable',
        'name',
    );

    // `secret` is NOT NULL: a factor row without a secret is a row that can
    // never answer a code, and nothing creates one. `key_ref`, `confirmed_at`
    // and `last_step` are nullable because null is the state every row starts
    // in: the application encrypter's key, enrolment not finished, no code
    // accepted.
    expect($nullable)->toBe([
        'id' => false,
        'identity_id' => false,
        'secret' => false,
        'key_ref' => true,
        'confirmed_at' => true,
        'last_step' => true,
        'created_at' => true,
        'updated_at' => true,
    ]);
});
