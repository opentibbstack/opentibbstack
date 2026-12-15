<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\RollsBackLandlordRows;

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
 *
 * Task P2-T0c moved the six tests that only read the schema into
 * IdentitySchemaShapeTest, unchanged, and put what is left on a transaction per
 * test instead of a rebuilt schema per test. Nothing here runs DDL.
 */

uses(RollsBackLandlordRows::class);

/**
 * Insert one identity row, with no model and no normalisation.
 *
 * `account_type` is named because task T2 made the column NOT NULL with no
 * default, so an insert that omits it is refused by the database. It is the
 * least-privileged of the four types that signs in at all, and unlike the
 * address beside it the value is tier C and safe in a committed fixture
 * (AGENTS.md rule 11).
 */
function p2t1IdentityRow(string $email): void
{
    DB::connection(LandlordMigrations::CONNECTION)->table(Identity::TABLE)->insert([
        'email' => $email,
        'password' => null,
        'account_type' => AccountType::PracticeUser->value,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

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

it('refuses a second identity whose email differs only in case', function (): void {
    // The collation is named in the migration rather than inherited, because
    // config/database.php reads the landlord collation from the environment: a
    // deployment setting a _bin or _cs collation would otherwise get a
    // case-sensitive index, two rows for one person, and a login that resolves
    // by exact case. This test asserts the schema, so it cannot be made to pass
    // or fail by an environment variable.
    //
    // The three variants were a dataset until task P2-T0c, which cost three
    // schema rebuilds to insert one row three times. They are three refusals
    // either way: each is asserted separately below, and each would fail this
    // test on its own.
    p2t1IdentityRow('max@example.invalid');

    foreach ([
        'an upper-case local part' => 'MAX@example.invalid',
        'an upper-case domain' => 'max@EXAMPLE.INVALID',
        'mixed case throughout' => 'Max@Example.Invalid',
    ] as $variant => $duplicate) {
        expect(static fn () => p2t1IdentityRow($duplicate))
            ->toThrow(QueryException::class, null, "The index accepted a duplicate with {$variant}.");
    }
});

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
