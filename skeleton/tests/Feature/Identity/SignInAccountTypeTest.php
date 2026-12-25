<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Identity\CreateIdentity;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\SetIdentityPassword;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\RollsBackLandlordRows;

/*
 * Which account types may sign in (Phase 2 deliverable 2, decision 0004,
 * task T9).
 *
 * MASTERPLAN: "Patient and third-party types are created now but get their
 * screens in Phase 9." AccountType's own docblock names this task as the place
 * the refusal lives: the enum carries no predicate, because "account type
 * decides how someone signs in. Role decides what they can do. Never use one as
 * a shortcut for the other", and a predicate on the enum would invite a caller
 * to decide locally.
 *
 * A refused type answers exactly as a wrong password does — same bytes, same
 * status — which SignInEnumerationTest proves across all five causes. What is
 * proved here is the rule itself, type by type, with a correct password each
 * time so that nothing else can be what refused it.
 */

uses(RollsBackLandlordRows::class);

const T9_TYPE_PASSWORD = 'correct horse battery';

/**
 * One identity of a given type, with a correct password set.
 */
function t9TypedIdentity(AccountType $type): Identity
{
    $identity = app(CreateIdentity::class)->create($type->value.'@example.invalid', $type);

    app(SetIdentityPassword::class)->set((int) $identity->id, T9_TYPE_PASSWORD);

    return $identity;
}

it('admits a practice user and a platform admin to the second factor', function (AccountType $type): void {
    $identity = t9TypedIdentity($type);

    $this->post('http://ots.test/sign-in', [
        'email' => $type->value.'@example.invalid',
        'password' => T9_TYPE_PASSWORD,
    ])->assertOk()->assertSee('One more step');

    expect(session()->get(PendingSecondFactor::IDENTITY_KEY))->toBe((int) $identity->id)
        // Admitted to the second factor is not signed in. MFA is mandatory for
        // both of these types from the first sign-in (deliverable 5).
        ->and($this->app->make('auth')->guard()->check())->toBeFalse();
})->with([
    'practice user' => [AccountType::PracticeUser],
    'platform admin' => [AccountType::PlatformAdmin],
]);

it('refuses a patient and a third party, with the correct password', function (AccountType $type): void {
    t9TypedIdentity($type);

    $baseline = (int) DB::connection(LandlordMigrations::CONNECTION)
        ->table(AuditEntry::TABLE)
        ->max('id');

    $this->post('http://ots.test/sign-in', [
        'email' => $type->value.'@example.invalid',
        'password' => T9_TYPE_PASSWORD,
    ])
        ->assertStatus(422)
        ->assertSee('Those sign-in details are not correct.')
        // The page never says that this is an account of a type that cannot
        // sign in here — that would confirm the address holds an account.
        ->assertDontSee($type->value);

    expect(session()->has(PendingSecondFactor::IDENTITY_KEY))->toBeFalse()
        // Nothing is audited: a refused attempt is not a login (AGENTS.md
        // rule 18), and the failed-attempt record is task T18's.
        ->and(AuditEntry::query()->where('id', '>', $baseline)->count())->toBe(0);
})->with([
    'patient' => [AccountType::Patient],
    'third party' => [AccountType::ThirdParty],
]);

it('covers every account type the platform names', function (): void {
    // Without this, a fifth type added later would be refused or admitted by
    // whatever the match arm happened to do, and no test here would notice.
    expect(AccountType::cases())->toHaveCount(4);
});
