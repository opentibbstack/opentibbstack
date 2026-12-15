<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\RollsBackLandlordRows;

/*
 * The account type on a stored identity (Phase 2 deliverable 2, decision 0004,
 * task T2).
 *
 * Deliverable 2 names four types and no others. What this file establishes is
 * which half of the system holds that line, because the two halves are not
 * equally strong and saying so is the point:
 *
 *  - The **database** refuses a row with no account type. NOT NULL, no default,
 *    strict mode on the landlord connection.
 *  - The **model** refuses a type the platform does not name. The column is a
 *    short string and accepts anything that fits, so the cast to `AccountType`
 *    is the only thing closing the set. A hand-written row can hold an unknown
 *    value and the database will keep it; reading it back through the model
 *    fails closed. That is a known gap, not a guarantee, and it is asserted
 *    below as a gap.
 *
 * The stronger shape — a MySQL ENUM, which would refuse the unknown value in
 * the database — was built first and rejected on a measurement recorded in the
 * migration: MySQL gives a NOT NULL ENUM an implicit default of its first value,
 * so an insert that omitted the column was accepted and stored `platform-admin`.
 * Refusing a value nobody can type, at the cost of silently granting the highest
 * privilege to a writer that forgets the column, is the wrong trade.
 *
 * Nothing here is enforcement. No sign-in reads the type, no MFA gate reads it,
 * and no patient or third-party account is refused anywhere: task T9 refuses
 * them at sign-in and task T14 enforces MFA.
 *
 * Addresses are under reserved example domains, which can never route anywhere.
 * The type itself is tier C (decision 0005) and is safe in a committed fixture,
 * unlike the address beside it (decision 0017, AGENTS.md rule 11).
 *
 * Every test writes rows through the model or the query builder and runs no DDL,
 * which is what {@see RollsBackLandlordRows} is for. No test asserts a literal
 * id: MySQL does not roll back AUTO_INCREMENT.
 */

uses(RollsBackLandlordRows::class);

/**
 * Insert one identity row, with no model and therefore no cast.
 *
 * Takes the raw value so a test can hand it something the enum does not name.
 * `$attributes` replaces the defaults entirely, so a test can also omit the
 * column altogether.
 *
 * @param  array<string, mixed>  $attributes
 */
function p2t2IdentityRow(array $attributes): void
{
    DB::connection(LandlordMigrations::CONNECTION)->table(Identity::TABLE)->insert($attributes + [
        'password' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('stores and reads back every account type the platform names', function (AccountType $type): void {
    $identity = new Identity;

    $identity->forceFill([
        'email' => 'max+'.$type->value.'@example.invalid',
        'account_type' => $type,
    ])->save();

    $stored = DB::connection(LandlordMigrations::CONNECTION)
        ->table(Identity::TABLE)
        ->where('id', $identity->id)
        ->value('account_type');

    // Asserted against the stored value as well as the model's attribute: what
    // the column holds is the wire format, and a cast that only round-tripped in
    // memory would leave the stored value unchecked.
    expect($stored)->toBe($type->value)
        ->and(Identity::query()->findOrFail($identity->id)->account_type)->toBe($type);
})->with(AccountType::cases());

it('fits every account type the platform names inside the column', function (): void {
    // The one thing holding the enum and the column together. The migration
    // writes the four values as a comment and a length, not as a call into
    // AccountType, because a migration that calls live code changes meaning when
    // that code changes — so nothing but this assertion stops a fifth type, or a
    // rename, from being too long for the column it has to live in.
    //
    // A value that did not fit would be refused by the database under strict
    // mode, so the failure would at least be loud; it would also be a release
    // that cannot store an account type the application offers.
    $length = (int) str_replace(['varchar(', ')'], '', (string) collect(
        Schema::connection(LandlordMigrations::CONNECTION)->getColumns(Identity::TABLE)
    )->firstWhere('name', 'account_type')['type']);

    $longest = max(array_map(
        static fn (AccountType $type): int => strlen($type->value),
        AccountType::cases(),
    ));

    expect($length)->toBeGreaterThan(0)
        ->and($longest)->toBeLessThanOrEqual($length);
});

it('refuses an identity with no account type at all', function (): void {
    // NOT NULL with no default, and the landlord connection runs in strict mode
    // (config/database.php), so the database refuses the row rather than
    // inventing a type. An account that is half built must not land as whichever
    // type a default named, because nothing downstream could tell it from a
    // deliberate one.
    //
    // The mirror of "accepts an identity with no password" in
    // IdentityEmailUniquenessTest: that column is nullable on purpose, this one
    // must never be.
    expect(static fn () => p2t2IdentityRow([
        'email' => 'max@example.invalid',
    ]))->toThrow(QueryException::class);
});

it('refuses an identity with no email the same way', function (): void {
    // The control. Without it, "the database refused the row above" and "strict
    // mode is off and MySQL filled something in" are indistinguishable: `email`
    // is also NOT NULL with no default, and omitting it is refused identically.
    //
    // This is exactly what a NOT NULL ENUM did *not* do. See the file header.
    expect(static fn () => p2t2IdentityRow([
        'account_type' => AccountType::PracticeUser->value,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('stores a type the platform does not name, and fails closed when the model reads it', function (): void {
    // A KNOWN GAP, documented as one. This test does not assert a guarantee: it
    // asserts the exact extent of what the schema does and does not do, so that
    // nobody reads the migration and believes the column is a closed set.
    //
    // The database keeps 'superuser' — it is a string of 16 characters or fewer
    // and the column has nothing to say about it. Only the cast closes the set,
    // and it closes it on the way out as well as on the way in: reading the row
    // through the model throws a ValueError rather than handing a caller an
    // account type the platform does not name. Failing closed on read is what
    // makes the gap survivable; it is not what makes it absent.
    //
    // Closing it in the database would need a CHECK constraint, which Laravel's
    // Blueprint cannot express, or an ENUM, which the migration explains was
    // rejected on a worse failure mode.
    p2t2IdentityRow([
        'email' => 'max@example.invalid',
        'account_type' => 'superuser',
    ]);

    expect(DB::connection(LandlordMigrations::CONNECTION)
        ->table(Identity::TABLE)
        ->where('email', 'max@example.invalid')
        ->value('account_type'))->toBe('superuser');

    // The attribute is read, not just the row: Eloquent casts lazily, so
    // hydrating the model is not what trips the enum — asking for the value is.
    expect(static fn () => Identity::query()->forEmail('max@example.invalid')->first()?->account_type)
        ->toThrow(ValueError::class);
});

it('refuses an account type the platform does not name, at the model', function (): void {
    // The cast's other half, on the way in. `forceFill()` bypasses the guard but
    // not the cast, so the enum refuses the value before any statement is built.
    // A ValueError rather than a QueryException is the tell that nothing reached
    // the database.
    //
    // The spaced spelling is in here on purpose: MASTERPLAN and decision 0004
    // write the types with spaces and the stored form is hyphenated, so a write
    // path that passed the prose spelling through must be refused. The column
    // itself would accept it — 'practice user' fits in 16 characters — which is
    // the gap above, seen from the write side.
    $identity = new Identity;

    expect(static fn () => $identity->forceFill([
        'email' => 'max@example.invalid',
        'account_type' => 'superuser',
    ]))->toThrow(ValueError::class)
        ->and(static fn () => (new Identity)->forceFill([
            'email' => 'max@example.invalid',
            'account_type' => 'practice user',
        ]))->toThrow(ValueError::class);
});

it('keeps the account type out of mass assignment', function (): void {
    // Task T2 adds a column and opens no write path: `$guarded = ['*']` with an
    // empty `$fillable` makes the model "totally guarded", and Model::fill()
    // throws MassAssignmentException for any attribute in that state. That is the
    // behaviour in force here — the application configures no
    // Model::preventSilentlyDiscardingAttributes() and no Model::shouldBeStrict(),
    // so the exception comes from the totally-guarded branch and not from strict
    // mode. The attribute is therefore never silently discarded either.
    //
    // Task T2a opens exactly what its writer needs, in one file, deliberately,
    // and audits the write (AGENTS.md rules 17 and 18). Until then an account
    // type cannot be set from an array that came from anywhere.
    $identity = new Identity;

    expect(static fn () => $identity->fill(['account_type' => AccountType::PlatformAdmin]))
        ->toThrow(MassAssignmentException::class)
        ->and(static fn () => Identity::query()->create([
            'email' => 'max@example.invalid',
            'account_type' => AccountType::PlatformAdmin,
        ]))->toThrow(MassAssignmentException::class);

    // Nothing was written by either attempt. Asserted on the address this test
    // used rather than on the table's row count, which is shared with whatever
    // else the process committed before the transaction opened.
    expect(DB::connection(LandlordMigrations::CONNECTION)
        ->table(Identity::TABLE)
        ->where('email', 'max@example.invalid')
        ->exists())->toBeFalse();
});
