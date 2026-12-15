<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Identity\EmailAddress;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\RollsBackLandlordRows;

/*
 * The model's half of the one normalisation (decision 0017, Phase 2 task T1).
 *
 * The function itself is specified in packages/core/tests/Unit, with no database
 * and no application. This file asserts the thing decision 0017 actually asks
 * for: that the *one* function is what every write and every lookup goes
 * through. Phase 3 replaces the unique plaintext index with a keyed hash of the
 * normalised address, so a write path or a lookup that folded differently would
 * stop finding an existing account, and the Phase 3 migration is where that
 * would first be noticed.
 *
 * Addresses are under reserved example domains, which can never route anywhere.
 *
 * Task P2-T0c put this file on a transaction per test instead of a rebuilt
 * schema per test. Every test here writes rows through the model and runs no
 * DDL.
 */

uses(RollsBackLandlordRows::class);

/**
 * Save one identity through the model.
 *
 * `forceFill()` rather than `create()`: nothing on this model is mass
 * assignable, because task T1 ships no write path and the task that ships one
 * opens exactly what it needs. Attributes still pass through the mutator, which
 * is what is under test.
 *
 * `account_type` is set because task T2 made the column NOT NULL with no
 * default, so a save that omits it is refused by the database. It is passed as
 * the enum case rather than its backed value, because the model casts the
 * attribute and this file writes through the model.
 */
function p2t1SavedIdentity(string $email): Identity
{
    $identity = new Identity;

    $identity->forceFill([
        'email' => $email,
        'account_type' => AccountType::PracticeUser,
    ])->save();

    return $identity;
}

it('normalises an address on the way in', function (): void {
    $identity = p2t1SavedIdentity('  Max@Example.Invalid  ');

    $stored = DB::connection(LandlordMigrations::CONNECTION)
        ->table(Identity::TABLE)
        ->where('id', $identity->id)
        ->value('email');

    // Asserted against the stored value, not the model's attribute: a mutator
    // that normalised only what it handed back would leave the index holding
    // whatever was typed.
    expect($stored)->toBe('max@example.invalid')
        ->and($identity->email)->toBe('max@example.invalid');
});

it('normalises through the one function', function (): void {
    // The guarantee decision 0017 asks for, stated as an identity rather than as
    // a repeated expectation: whatever the function folds, the model folds.
    $typed = "  Max.Mustermann+Practice@Example.Invalid \n";

    $identity = p2t1SavedIdentity($typed);

    expect($identity->email)->toBe(EmailAddress::normalise($typed));
});

it('looks up through the same normalisation', function (): void {
    $identity = p2t1SavedIdentity('max@example.invalid');

    $found = Identity::query()->forEmail('  MAX@Example.Invalid  ')->first();

    expect($found)->not->toBeNull()
        ->and($found?->id)->toBe($identity->id);
});

it('binds the normalised address, not the typed one', function (): void {
    // Proved on the query rather than on its result, so it holds whatever the
    // configured collation happens to be: after Phase 3 the lookup is against a
    // keyed hash, which has no collation at all, and a lookup that bound the
    // typed address would find nothing.
    $bindings = Identity::query()->forEmail('  MAX@Example.Invalid  ')->getQuery()->getBindings();

    expect($bindings)->toBe(['max@example.invalid']);
});

it('finds nothing for an address that differs beyond case', function (): void {
    // Normalisation folds case and whitespace and nothing else, so a dot or a
    // plus tag is a different account and the lookup must miss.
    p2t1SavedIdentity('max.mustermann@example.invalid');

    expect(Identity::query()->forEmail('maxmustermann@example.invalid')->first())->toBeNull()
        ->and(Identity::query()->forEmail('max.mustermann+practice@example.invalid')->first())->toBeNull();
});

it('keeps the address out of the model\'s array form only when it must', function (): void {
    // The password hash is hidden; the address is not. An address has to be
    // rendered by a sign-in screen, a tenant picker and an impersonation banner,
    // and hiding it here would move the problem into every caller. AGENTS.md
    // rule 11 bans logs, exception messages, URLs, cache keys, queue payloads,
    // analytics and committed fixtures, not a rendered page.
    $identity = p2t1SavedIdentity('max@example.invalid');

    expect($identity->toArray())->toHaveKey('email')
        ->and($identity->toArray())->not->toHaveKey('password');
});
