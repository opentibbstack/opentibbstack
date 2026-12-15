<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * One identity per address (Phase 2 deliverable 1, decision 0017, task T1).
 *
 * The assertions here are about the schema, not the model: a constraint the
 * database enforces holds for a hand-written row, a seeder and a future
 * procedural page, and a constraint only the model enforces does not. Phase 2's
 * goal is "one identity per person", and the unique index is what makes that an
 * invariant rather than a check the application hopes it ran.
 *
 * Every row is inserted through the query builder, which bypasses the model's
 * normalisation on purpose — what is under test is what the database refuses.
 * The model's half is in IdentityEmailNormalisationTest.
 *
 * The assertions stop at "the database refused it". They deliberately do not
 * read the refusal: MySQL's duplicate-entry message carries the value that
 * collided, which for this column is an email address (decision 0017, AGENTS.md
 * rule 11). Reporting a duplicate by row id, and proving no address reaches a
 * log line or an exception message, belongs with the task that ships the first
 * write path and therefore owns the reporting — task T2a.
 *
 * Addresses are under reserved example domains, which can never route anywhere.
 */

uses(RefreshesLandlordDatabase::class);

/**
 * Insert one identity row, with no model and no normalisation.
 */
function p2t1IdentityRow(string $email): void
{
    DB::connection(LandlordMigrations::CONNECTION)->table(Identity::TABLE)->insert([
        'email' => $email,
        'password' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('creates the identities table on the landlord connection', function (): void {
    expect(Schema::connection(LandlordMigrations::CONNECTION)->hasTable(Identity::TABLE))->toBeTrue();
});

it('builds every column an identity needs, and no others', function (): void {
    // The absences are the point as much as the presences: no name, no remember
    // token, no account type, no MFA column and no verification timestamp. Each
    // belongs to a later task and arrives in its own migration (AGENTS.md rules
    // 1 and 23), so whoever adds one changes this list and has to say why.
    $types = array_column(
        Schema::connection(LandlordMigrations::CONNECTION)->getColumns(Identity::TABLE),
        'type_name',
        'name',
    );

    expect($types)->toBe([
        'id' => 'bigint',
        'email' => 'varchar',
        'password' => 'varchar',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ]);
});

it('accepts an identity with no password', function (): void {
    // A passkey-only account (task T13) and an invited account that has not set
    // a password have none. Null means unauthenticatable by password, which is
    // the correct answer for both.
    p2t1IdentityRow('max@example.invalid');

    $nullable = array_column(
        Schema::connection(LandlordMigrations::CONNECTION)->getColumns(Identity::TABLE),
        'nullable',
        'name',
    );

    expect($nullable['password'])->toBeTrue()
        ->and($nullable['email'])->toBeFalse();
});

it('refuses a second identity with the same email', function (): void {
    p2t1IdentityRow('max@example.invalid');

    expect(static fn () => p2t1IdentityRow('max@example.invalid'))
        ->toThrow(QueryException::class);
});

it('refuses a second identity whose email differs only in case', function (string $duplicate): void {
    // The collation is named in the migration rather than inherited, because
    // config/database.php reads the landlord collation from the environment: a
    // deployment setting a _bin or _cs collation would otherwise get a
    // case-sensitive index, two rows for one person, and a login that resolves
    // by exact case. This test asserts the schema, so it cannot be made to pass
    // or fail by an environment variable.
    p2t1IdentityRow('max@example.invalid');

    expect(static fn () => p2t1IdentityRow($duplicate))
        ->toThrow(QueryException::class);
})->with([
    'an upper-case local part' => ['MAX@example.invalid'],
    'an upper-case domain' => ['max@EXAMPLE.INVALID'],
    'mixed case throughout' => ['Max@Example.Invalid'],
]);

it('accepts two identities whose addresses differ beyond case', function (): void {
    // The other side of the same index: folding case must not fold anything
    // else. A dot and a plus tag make a different address, so they make a
    // different account.
    p2t1IdentityRow('max.mustermann@example.invalid');
    p2t1IdentityRow('maxmustermann@example.invalid');
    p2t1IdentityRow('max+practice@example.invalid');

    $count = DB::connection(LandlordMigrations::CONNECTION)->table(Identity::TABLE)->count();

    expect($count)->toBe(3);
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
    $indexes = collect(Schema::connection(LandlordMigrations::CONNECTION)->getIndexes(Identity::TABLE))
        ->mapWithKeys(static fn (array $index): array => [implode(',', $index['columns']) => $index]);

    expect($indexes->keys()->sort()->values()->all())->toBe(['email', 'id'])
        ->and($indexes['email']['unique'])->toBeTrue()
        ->and($indexes['email']['primary'])->toBeFalse();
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
