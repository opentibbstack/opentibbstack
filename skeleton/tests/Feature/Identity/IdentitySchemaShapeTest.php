<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Models\Landlord\Identity;
use OpenTibbStack\Core\Models\Landlord\IdentityTenant;
use Tests\Support\MigratesLandlordOnce;

/*
 * The shape of the identity and membership tables (Phase 2 deliverables 1 and 2,
 * decisions 0004, 0008 and 0017, tasks T1 and T2).
 *
 * Split out of IdentityEmailUniquenessTest and IdentityMembershipTest by task
 * P2-T0c, with every assertion and every comment carried over unchanged. These
 * tests read the schema and write nothing — no row, no audit entry, not even a
 * temporary table — so they need the schema to exist and need nothing undone
 * afterwards. They are the one case {@see MigratesLandlordOnce} is for: the
 * landlord schema is built once for the whole process and these tests add
 * nothing to the bill.
 *
 * A test that writes a row belongs in the file it came from, not here. Task T2
 * added one, for the account-type column's declaration; what that declaration
 * makes the database do, and what it does not, is proved against real inserts in
 * AccountTypeColumnTest.
 */

uses(MigratesLandlordOnce::class);

it('creates the identities table on the landlord connection', function (): void {
    expect(Schema::connection(LandlordMigrations::CONNECTION)->hasTable(Identity::TABLE))->toBeTrue();
});

it('builds every column an identity needs, and no others', function (): void {
    // The absences are the point as much as the presences: no name, no remember
    // token, no MFA column and no verification timestamp. Each belongs to a
    // later task and arrives in its own migration (AGENTS.md rules 1 and 23), so
    // whoever adds one changes this list and has to say why.
    //
    // `account_type` was one of those absences until task T2, which added it in
    // its own migration as deliverable 2 asks. It sits after `password` because
    // that is where the migration puts it, and the comparison is ordered.
    //
    // `credential_version` was another until task T14, which added it in its own
    // migration too (decision 0023 section 7). It sits between `password` and
    // `account_type` because each `after()` puts its column immediately after
    // `password`, and T14's migration ran last. It is a counter and not an MFA
    // column: the factors still live in their own tables.
    $types = array_column(
        Schema::connection(LandlordMigrations::CONNECTION)->getColumns(Identity::TABLE),
        'type_name',
        'name',
    );

    expect($types)->toBe([
        'id' => 'bigint',
        'email' => 'varchar',
        'password' => 'varchar',
        'credential_version' => 'bigint',
        'account_type' => 'varchar',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ]);
});

it('names the email column collation rather than inheriting it', function (): void {
    $column = collect(Schema::connection(LandlordMigrations::CONNECTION)->getColumns(Identity::TABLE))
        ->firstWhere('name', 'email');

    expect($column)->not->toBeNull()
        ->and($column['collation'])->toBe('utf8mb4_unicode_ci')
        ->and($column['type'])->toBe('varchar(254)');
});

it('indexes the email once, over the whole value', function (): void {
    // Decision 0017 permits one unique index on the plaintext for the duration
    // of Phase 2 and no second index. AGENTS.md rule 13 forbids a prefix,
    // partial or functional index on a column that reveals a name, now and
    // after Phase 3 replaces this index with a hashed one.
    //
    // The absence of an index on `account_type` is deliberate (task T2): four
    // values over the whole platform give no selectivity, and nothing in Phase 2
    // queries by type, unlike tenants.state, which tenant iteration reads. The
    // column holds no personal data, so rule 13 does not forbid one — a later
    // index is a deliberate change in the phase that has the query, and it
    // changes this list.
    $indexes = collect(Schema::connection(LandlordMigrations::CONNECTION)->getIndexes(Identity::TABLE))
        ->mapWithKeys(static fn (array $index): array => [implode(',', $index['columns']) => $index]);

    expect($indexes->keys()->sort()->values()->all())->toBe(['email', 'id'])
        ->and($indexes['email']['unique'])->toBeTrue()
        ->and($indexes['email']['primary'])->toBeFalse();
});

it('declares the account type NOT NULL with no default', function (): void {
    // The reason tenants.state has no default either: a half-built account must
    // not land as whichever type a default named. With strict mode on the
    // landlord connection (config/database.php) this is what makes the database
    // refuse an insert that omits the column — asserted against a real insert in
    // AccountTypeColumnTest. This test asserts the declaration behind it.
    $column = collect(Schema::connection(LandlordMigrations::CONNECTION)->getColumns(Identity::TABLE))
        ->firstWhere('name', 'account_type');

    expect($column)->not->toBeNull()
        ->and($column['nullable'])->toBeFalse()
        ->and($column['default'])->toBeNull()
        ->and($column['type'])->toBe('varchar(16)');
});

it('has no foreign keys', function (): void {
    // An identity is central. It belongs to no tenant, which is the whole point
    // of one login for the platform: the membership table is what links it to a
    // practice.
    expect(Schema::connection(LandlordMigrations::CONNECTION)->getForeignKeys(Identity::TABLE))->toBe([]);
});

it('has no key reference column yet, on purpose', function (): void {
    // Phase 3 deliverable 11 re-wraps the address onto the platform key and
    // replaces the unique plaintext index with a unique hashed index, recording
    // the key reference the way decision 0016 records it for audit rows. A
    // column named for a key design that does not exist yet would be a guess
    // (AGENTS.md rule 1). This test records the gap: whoever closes it changes
    // this file.
    $columns = array_column(
        Schema::connection(LandlordMigrations::CONNECTION)->getColumns(Identity::TABLE),
        'name',
    );

    expect($columns)->not->toContain('key_ref')
        ->and($columns)->not->toContain('email_hash');
});

it('creates the membership table on the landlord connection', function (): void {
    expect(Schema::connection(LandlordMigrations::CONNECTION)->hasTable(IdentityTenant::TABLE))->toBeTrue();
});

it('builds every column a membership needs, and no others', function (): void {
    // No suspension column: a suspended membership exists and admits nothing, so
    // it is task T15's column on this row rather than a deleted row. No default
    // or last-used tenant either; the tenant picker is deliverable 4 and may not
    // want one.
    $types = array_column(
        Schema::connection(LandlordMigrations::CONNECTION)->getColumns(IdentityTenant::TABLE),
        'type_name',
        'name',
    );

    expect($types)->toBe([
        'id' => 'bigint',
        'identity_id' => 'bigint',
        'tenant_id' => 'bigint',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ]);
});

it('restricts both foreign keys rather than cascading either', function (): void {
    $foreignKeys = collect(Schema::connection(LandlordMigrations::CONNECTION)->getForeignKeys(IdentityTenant::TABLE))
        ->mapWithKeys(static fn (array $key): array => [implode(',', $key['columns']) => $key]);

    expect($foreignKeys->keys()->sort()->values()->all())->toBe(['identity_id', 'tenant_id']);

    foreach (['identity_id' => Identity::TABLE, 'tenant_id' => 'tenants'] as $column => $table) {
        expect($foreignKeys[$column]['foreign_table'])->toBe($table)
            ->and($foreignKeys[$column]['foreign_columns'])->toBe(['id'])
            ->and($foreignKeys[$column]['on_delete'])->toBe('restrict')
            ->and($foreignKeys[$column]['on_update'])->toBe('restrict');
    }
});

it('indexes the pair uniquely and nothing that reveals personal data', function (): void {
    // Both indexed columns are record ids, so no index here falls under
    // AGENTS.md rule 13.
    //
    // Three indexes, and the shape is the one the migration's declaration order
    // produces: the primary key, the unique pair, and the single-column index
    // MySQL adds for the tenant_id foreign key because no existing index starts
    // with that column. There is deliberately no fourth index on identity_id —
    // the unique pair already covers it as its leftmost column. A fourth one
    // appearing here means the unique index stopped being declared before the
    // foreign keys.
    $indexes = collect(Schema::connection(LandlordMigrations::CONNECTION)->getIndexes(IdentityTenant::TABLE))
        ->mapWithKeys(static fn (array $index): array => [implode(',', $index['columns']) => $index]);

    expect($indexes)->toHaveKey('identity_id,tenant_id')
        ->and($indexes['identity_id,tenant_id']['unique'])->toBeTrue()
        ->and($indexes->keys()->sort()->values()->all())->toBe([
            'id',
            'identity_id,tenant_id',
            'tenant_id',
        ]);
});
