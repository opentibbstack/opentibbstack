<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Exceptions\AccountTypeIsSetOnce;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\RollsBackLandlordRows;

/*
 * An account type is written with the row and never changed (Phase 2
 * deliverable 2, decision 0004, task T2a).
 *
 * Decision 0004: "Account type decides how someone signs in." Changing one is
 * therefore a privilege change in substance, and it would need its own audit
 * action, its own re-authentication and a decision about the records the old type
 * reached. None of those exist in Phase 2, so the operation does not exist, and
 * the model refuses it rather than leaving the rule in a docblock for a writer to
 * honour.
 *
 * What is asserted here is which half of the system holds that line, in the same
 * spirit as AccountTypeColumnTest:
 *
 *  - The **model** refuses every Eloquent route to the change, including the
 *    quiet ones, which reach no event and are stopped at performUpdate().
 *  - The **database** refuses nothing. `identities` is not a protected table, so
 *    a query-builder UPDATE goes through. That is a known gap, asserted below as
 *    a gap, and it is what decision 0007's narrower application account would
 *    close in Phase 4.
 *
 * Addresses are under reserved example domains. The account type is tier C and is
 * safe in a committed fixture, unlike the address beside it.
 *
 * Nothing here runs DDL or calls DB::purge().
 */

uses(RollsBackLandlordRows::class);

/**
 * One saved identity, written the way CreateIdentity writes one.
 */
function t2aSavedIdentity(string $address, AccountType $type = AccountType::Patient): Identity
{
    $identity = new Identity;

    $identity->forceFill([
        'email' => $address,
        'password' => null,
        'account_type' => $type,
    ])->save();

    return $identity;
}

it('refuses a changed account type on save', function (): void {
    $identity = t2aSavedIdentity('p2t2a-once@example.invalid');

    $identity->forceFill(['account_type' => AccountType::PlatformAdmin]);

    expect(static fn () => $identity->save())->toThrow(AccountTypeIsSetOnce::class);

    expect(DB::connection(LandlordMigrations::CONNECTION)->table(Identity::TABLE)
        ->where('id', $identity->id)
        ->value('account_type'))->toBe(AccountType::Patient->value);
});

it('refuses a changed account type on a quiet save, which no event would see', function (): void {
    // saveQuietly() runs inside withoutEvents(), so the `updating` listener never
    // fires. performUpdate() is what stops this one, which is why there are two
    // walls and not one.
    $identity = t2aSavedIdentity('p2t2a-once@example.invalid');

    $identity->forceFill(['account_type' => AccountType::PracticeUser]);

    expect(static fn () => $identity->saveQuietly())->toThrow(AccountTypeIsSetOnce::class);

    expect(DB::connection(LandlordMigrations::CONNECTION)->table(Identity::TABLE)
        ->where('id', $identity->id)
        ->value('account_type'))->toBe(AccountType::Patient->value);
});

it('names the row and nothing else in the refusal', function (): void {
    $address = 'p2t2a-once@example.invalid';
    $identity = t2aSavedIdentity($address);

    $identity->forceFill(['account_type' => AccountType::PlatformAdmin]);

    $caught = null;

    try {
        $identity->save();
    } catch (AccountTypeIsSetOnce $refusal) {
        $caught = $refusal;
    }

    expect($caught)->toBeInstanceOf(AccountTypeIsSetOnce::class)
        ->and($caught->id)->toBe($identity->id)
        ->and($caught->getMessage())->toContain('identity ['.$identity->id.']')
        ->and($caught->getMessage())->toContain('decision 0004')
        // The address beside it is encrypted data, and neither type is named:
        // the id is what identifies the account (AGENTS.md rule 11).
        ->and($caught->getMessage())->not->toContain($address)
        ->and($caught->getMessage())->not->toContain('p2t2a-once')
        ->and($caught->getMessage())->not->toContain(AccountType::PlatformAdmin->value)
        ->and($caught->getMessage())->not->toContain(AccountType::Patient->value);
});

it('lets an identity be saved when its account type has not moved', function (): void {
    // The control. A refusal that fired on every update would stop task T9 from
    // ever writing a password, and would have looked identical in the tests
    // above.
    $identity = t2aSavedIdentity('p2t2a-once@example.invalid');

    $identity->forceFill(['password' => 'not-a-real-hash']);

    expect($identity->save())->toBeTrue();

    // And again with the type re-stated as the value it already holds, which
    // isDirty() reads as no change.
    $identity->forceFill(['account_type' => AccountType::Patient]);

    expect($identity->save())->toBeTrue()
        ->and(DB::connection(LandlordMigrations::CONNECTION)->table(Identity::TABLE)
            ->where('id', $identity->id)
            ->value('account_type'))->toBe(AccountType::Patient->value);
});

it('does not refuse an insert, which is where the type is written', function (): void {
    // `saving` fires for the insert too, and the attribute is dirty there by
    // definition, which is why the listener is on `updating`. If this ever fails,
    // no identity can be created at all.
    $identity = t2aSavedIdentity('p2t2a-once@example.invalid', AccountType::ThirdParty);

    expect($identity->exists)->toBeTrue()
        ->and(Identity::query()->findOrFail($identity->id)->account_type)
        ->toBe(AccountType::ThirdParty);
});

it('does not stop a query-builder update, which is the known gap', function (): void {
    // A KNOWN GAP, documented as one. This asserts the exact extent of what the
    // model does and does not do, so that nobody reads the refusal and believes
    // the column is immutable.
    //
    // `identities` is not a protected table, so StatementPolicy has nothing to
    // say about this statement, and the tenant write gate only inspects the
    // tenant connection. Closing it needs decision 0007's narrower application
    // account, which arrives in Phase 4.
    $identity = t2aSavedIdentity('p2t2a-once@example.invalid');

    $changed = DB::connection(LandlordMigrations::CONNECTION)
        ->table(Identity::TABLE)
        ->where('id', $identity->id)
        ->update(['account_type' => AccountType::PlatformAdmin->value]);

    expect($changed)->toBe(1)
        ->and(Identity::query()->findOrFail($identity->id)->account_type)
        ->toBe(AccountType::PlatformAdmin);
});
