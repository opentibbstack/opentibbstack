<?php

declare(strict_types=1);

use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\RecoveryCodes;
use OpenTibbStack\Core\Identity\SignInSession;
use OpenTibbStack\Core\Identity\VerifyCredentials;
use OpenTibbStack\Core\Identity\VerifyTotp;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * One whole returning sign-in (Phase 2 deliverable 5, task T14).
 *
 * Every other file in this suite short-circuits the second visit: enrolment marks
 * the session as having passed a factor, so a test can enrol and press Continue
 * in one session and never type a code at the code screen at all. This file is
 * the path a real person takes every day **after** the first one — password, code
 * screen, code, Continue — and it is the one nothing else covers end to end.
 *
 * Audit assertions count after $this->landlordAuditBaseline.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, RecoveryFixtures::class);

it('signs somebody in on a visit that does not follow an enrolment', function (): void {
    // The first visit: enrol, create the codes, finish, leave.
    [$identity, $secret] = $this->totpEnrolled();

    $this->recoveryCreate();

    $this->post('http://ots.test/sign-in/continue')->assertRedirect('/account');

    $this->post('http://ots.test/sign-out')->assertRedirect('/sign-in');

    expect($this->app->make('auth')->guard()->check())->toBeFalse();

    // The second visit, in the same browser. Nothing is enrolled here and nothing
    // is created: the account already holds everything it needs.
    $baseline = (int) AuditEntry::query()->max('id');

    $this->post('http://ots.test/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => self::PASSWORD,
    ])->assertRedirect('/sign-in/totp');

    // A step on from the code the enrolment spent, so the code is not a replay.
    $this->travel(60)->seconds();

    $this->get('http://ots.test/sign-in/totp')->assertOk()->assertSee('Enter your code');

    $this->post('http://ots.test/sign-in/totp', ['code' => $this->totpCode($secret)])
        ->assertOk()
        ->assertSee('Second step complete');

    // Ten codes, so the page offers Continue rather than the create control.
    expect($this->unusedRecoveryCodes((int) $identity->id))->toBe(10);

    $this->post('http://ots.test/sign-in/continue')->assertRedirect('/account');

    $this->get('http://ots.test/account')->assertOk()->assertSee('Signed in');

    expect($this->app->make('auth')->guard()->check())->toBeTrue()
        ->and($this->app->make('auth')->guard()->id())->toBe((int) $identity->id)
        // What the signed-in session keeps, for task T17 and the Phase 4
        // dashboard.
        ->and(session()->get(PendingSecondFactor::FACTOR_METHOD_KEY))->toBe(VerifyTotp::SECOND_FACTOR)
        ->and(session()->get(PendingSecondFactor::FACTOR_AT_KEY))->toBeInt();

    // And what it throws away, including the credential version: a signed-in
    // session has nothing to compare it against, and task T17 is what reads it
    // again.
    foreach ([
        PendingSecondFactor::IDENTITY_KEY,
        PendingSecondFactor::SINCE_KEY,
        PendingSecondFactor::CREDENTIAL_VERSION_KEY,
        PendingSecondFactor::SECOND_FACTOR_KEY,
        PendingSecondFactor::SECOND_FACTOR_METHOD_KEY,
        PendingSecondFactor::SECOND_FACTOR_IDENTITY_KEY,
    ] as $key) {
        expect(session()->has($key))->toBeFalse();
    }

    // Three entries for the whole visit, in order, and no fourth: nothing is
    // enrolled, nothing is created, and no recovery code is spent.
    $actions = array_map(
        static fn (AuditEntry $entry): string => $entry->action,
        AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all(),
    );

    expect($actions)->toBe([
        VerifyCredentials::AUDIT_ACTION_VERIFIED,
        VerifyTotp::AUDIT_ACTION_VERIFIED,
        SignInSession::AUDIT_ACTION_SIGNED_IN,
    ])
        ->and($actions)->not->toContain(RecoveryCodes::AUDIT_ACTION_CREATED);
});

it('does not ask a returning person for codes they already have', function (): void {
    // The missing-codes refusal is about enrolment, not about every sign-in: a
    // returning person with a set still gets Continue, and the second-factor page
    // does not name the number while there are more than three.
    [$identity, $secret] = $this->totpEnrolled();

    $this->recoveryCreate();

    $this->post('http://ots.test/sign-in/continue')->assertRedirect('/account');
    $this->post('http://ots.test/sign-out');

    $this->totpSignIn();
    $this->travel(60)->seconds();

    $this->post('http://ots.test/sign-in/totp', ['code' => $this->totpCode($secret)])
        ->assertOk()
        ->assertSee('Choose Continue')
        ->assertDontSee('Create recovery codes')
        ->assertDontSee('recovery codes left');

    expect($this->unusedRecoveryCodes((int) $identity->id))->toBe(10);
});
