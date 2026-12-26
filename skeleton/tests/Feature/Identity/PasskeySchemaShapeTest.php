<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Identity\PasskeyFactor;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\MigratesLandlordOnce;

/*
 * The shape of the passkey table (Phase 2 deliverable 5, decisions 0016 and 0021,
 * task T13).
 *
 * These tests read the schema and write nothing, which is what
 * {@see MigratesLandlordOnce} is for: the landlord schema is built once for the
 * whole process and these add nothing to the bill.
 */

uses(MigratesLandlordOnce::class);

it('creates the identity_passkey table on the landlord connection', function (): void {
    expect(Schema::connection(LandlordMigrations::CONNECTION)->hasTable(PasskeyFactor::TABLE))->toBeTrue();
});

it('builds every column a credential needs, and no others', function (): void {
    // The absences are the point as much as the presences. There is no `aaguid`
    // (it means nothing without a metadata service, which decision 0021 section 5
    // keeps off, and `attestation: none` zeroes it anyway), no user-verification
    // column (the flag is not required and not recorded), no recovery code and no
    // `disabled_at` (task T14), and no failed-attempt counter (task T18). Each
    // belongs to a later task and arrives in its own migration (AGENTS.md rules 1
    // and 23), so whoever adds one changes this list and has to say why.
    $types = array_column(
        Schema::connection(LandlordMigrations::CONNECTION)->getColumns(PasskeyFactor::TABLE),
        'type_name',
        'name',
    );

    expect($types)->toBe([
        'id' => 'bigint',
        'identity_id' => 'bigint',
        // Bytes, not characters: a collation has no business touching either.
        'credential_id' => 'varbinary',
        'public_key' => 'blob',
        'label' => 'text',
        'key_ref' => 'char',
        'transports' => 'varchar',
        'sign_count' => 'bigint',
        'last_used_at' => 'timestamp',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ]);
});

it('sizes the credential id to the specification maximum', function (): void {
    $column = collect(Schema::connection(LandlordMigrations::CONNECTION)->getColumns(PasskeyFactor::TABLE))
        ->firstWhere('name', 'credential_id');

    // 1023 bytes is the WebAuthn maximum for a credential id. The unique index
    // over it is 1023 bytes, inside InnoDB's 3072-byte index-prefix limit, so it
    // covers the whole value and needs no prefix — which AGENTS.md rule 13 would
    // forbid in any case.
    expect($column)->not->toBeNull()
        ->and($column['type'])->toBe('varbinary(1023)');
});

it('indexes the identity and the credential id, and nothing else, ever', function (): void {
    // AGENTS.md rule 13 forbids an index that reveals a stored value, and
    // decision 0021 section 4 says there is none on `label` now or later. A
    // credential id is random bytes and reveals no plaintext and no name prefix,
    // so its unique index is permitted — and it is what makes one credential
    // belong to one account platform-wide.
    $indexes = collect(Schema::connection(LandlordMigrations::CONNECTION)->getIndexes(PasskeyFactor::TABLE))
        ->mapWithKeys(static fn (array $index): array => [implode(',', $index['columns']) => $index]);

    expect($indexes->keys()->sort()->values()->all())->toBe(['credential_id', 'id', 'identity_id'])
        ->and($indexes['credential_id']['unique'])->toBeTrue()
        ->and($indexes['credential_id']['primary'])->toBeFalse()
        // Not unique: many passkeys per identity, capped by the service.
        ->and($indexes['identity_id']['unique'])->toBeFalse();
});

it('restricts the identity foreign key on update and on delete', function (): void {
    // Task T13 ships no delete path for either side, so the rule is a statement
    // about a path that does not exist yet and it fails closed: a later task that
    // removes an identity has to deal with its credentials explicitly rather than
    // discovering that a cascade quietly removed one.
    $keys = Schema::connection(LandlordMigrations::CONNECTION)->getForeignKeys(PasskeyFactor::TABLE);

    expect($keys)->toHaveCount(1)
        ->and($keys[0]['columns'])->toBe(['identity_id'])
        ->and($keys[0]['foreign_table'])->toBe(Identity::TABLE)
        ->and($keys[0]['foreign_columns'])->toBe(['id'])
        ->and($keys[0]['on_update'])->toBe('restrict')
        ->and($keys[0]['on_delete'])->toBe('restrict');
});

it('makes the columns a row starts without nullable, and the rest not', function (): void {
    $nullable = array_column(
        Schema::connection(LandlordMigrations::CONNECTION)->getColumns(PasskeyFactor::TABLE),
        'nullable',
        'name',
    );

    // `credential_id`, `public_key` and `label` are NOT NULL: a credential row
    // without any of the three is a row that can never answer a ceremony, and
    // nothing creates one. `key_ref`, `transports` and `last_used_at` are
    // nullable because null is the state every row starts in — the application
    // encrypter's key, an authenticator that reported no transport, and a
    // credential that has not been used yet.
    expect($nullable)->toBe([
        'id' => false,
        'identity_id' => false,
        'credential_id' => false,
        'public_key' => false,
        'label' => false,
        'key_ref' => true,
        'transports' => true,
        'sign_count' => false,
        'last_used_at' => true,
        'created_at' => true,
        'updated_at' => true,
    ]);
});

it('defaults the signature counter to zero', function (): void {
    $column = collect(Schema::connection(LandlordMigrations::CONNECTION)->getColumns(PasskeyFactor::TABLE))
        ->firstWhere('name', 'sign_count');

    // Zero is what an authenticator that does not count reports, and it is the
    // state a freshly registered credential is in.
    expect($column)->not->toBeNull()
        ->and((int) $column['default'])->toBe(0);
});
