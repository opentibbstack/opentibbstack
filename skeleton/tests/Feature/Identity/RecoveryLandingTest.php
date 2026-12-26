<?php

declare(strict_types=1);

use OpenTibbStack\Core\Contracts\ChoosesSecondFactor;
use OpenTibbStack\Core\Contracts\VerifiesRecoveryCodes;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\RecoveryCode;
use OpenTibbStack\Core\Identity\TotpFactor;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * Where a recovery code is offered, and where it is the destination (Phase 2
 * deliverable 5, decision 0023, proposal 0006, task T14).
 *
 * Task T14 changed **one cell** of the table `SecondFactorLanding` implements: an
 * account whose only factor is a passkey, on an installation with passkeys
 * switched off, now lands on the recovery screen when it holds an unused code and
 * keeps the dead end when it does not. Every other row is task T13's and is
 * asserted unchanged in `SecondFactorLandingTest`.
 *
 * The rest of this file is about the two questions proposal 0006 added:
 * `offersRecovery()`, which decides whether a working screen shows the link, and
 * `recoveryCodesRemaining()`, which the second-factor page and the sign-in
 * controller both read.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, PasskeyFixtures::class, RecoveryFixtures::class);

it('sends a passkey-only account with codes to the recovery screen', function (): void {
    $this->enablePasskeys();

    [$identityId] = $this->passkeyEnrolled();

    // The codes are created while the passkey can still be used, which is the
    // only way this account could ever have got any.
    $this->recoveryCreate();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');

    $this->enablePasskeys(false);

    $this->post(self::PASSKEY_ORIGIN.'/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => self::PASSWORD,
    ])->assertRedirect('/sign-in/recovery');

    expect(app(ChoosesSecondFactor::class)->destination())
        ->toBe(ChoosesSecondFactor::DESTINATION_RECOVERY)
        ->and($this->unusedRecoveryCodes($identityId))->toBe(RecoveryCode::SET_SIZE);

    // And the screen really serves them.
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/recovery')
        ->assertOk()
        ->assertSee('Use a recovery code');
});

it('keeps the dead end for a passkey-only account with no codes', function (): void {
    $this->enablePasskeys();

    $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');

    $this->enablePasskeys(false);

    // Unchanged from task T13: with no code there is nothing this person can do,
    // and an operator runs ots:reset-identity-factors.
    $this->post(self::PASSKEY_ORIGIN.'/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => self::PASSWORD,
    ])
        ->assertOk()
        ->assertSee('Your second step is not available');

    expect(app(ChoosesSecondFactor::class)->destination())
        ->toBe(ChoosesSecondFactor::DESTINATION_UNAVAILABLE);
});

it('offers the recovery link on the wrong-host page', function (): void {
    $this->enablePasskeys();

    $this->passkeyEnrolled();

    $this->recoveryCreate();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');

    // Passkeys stay on; the password is typed on the other central host. The
    // person can fix that by opening the canonical one, and should not spend a
    // single-use code to avoid the trip — so the address comes first and the code
    // is offered after it.
    $this->post('http://ots.test/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => self::PASSWORD,
    ])
        ->assertOk()
        ->assertSee('Passkeys are set up on another address')
        ->assertSee('Use a recovery code instead');

    expect(app(ChoosesSecondFactor::class)->destination())
        ->toBe(ChoosesSecondFactor::DESTINATION_WRONG_HOST)
        ->and(app(ChoosesSecondFactor::class)->offersRecovery())->toBeTrue();
});

it('offers no recovery link on the wrong-host page without codes', function (): void {
    $this->enablePasskeys();

    $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');

    $this->post('http://ots.test/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => self::PASSWORD,
    ])
        ->assertOk()
        ->assertSee('Passkeys are set up on another address')
        ->assertDontSee('Use a recovery code instead');
});

it('offers the recovery link on the code screen only when there is a code', function (): void {
    [$identity] = $this->totpEnrolled();

    $this->post('http://ots.test/sign-out');
    $this->totpSignIn();

    $this->get('http://ots.test/sign-in/totp')
        ->assertOk()
        ->assertDontSee('Use a recovery code instead');

    // Back into a session that can create a set, then out again.
    $this->travel(60)->seconds();
    $this->post('http://ots.test/sign-in/totp', ['code' => $this->totpCode($this->totpSecret((int) $identity->id))])
        ->assertOk();

    $this->recoveryCreate();

    $this->post('http://ots.test/sign-out');
    $this->totpSignIn();

    $this->get('http://ots.test/sign-in/totp')
        ->assertOk()
        ->assertSee('Use a recovery code instead');
});

it('offers no recovery to an account with codes and no confirmed factor', function (): void {
    // The half of `offersRecovery()` that is easy to forget: a code is a way back
    // into an account that has a second factor, never a substitute for enrolling
    // one.
    [$identity] = $this->totpEnrolled();

    $this->recoveryCreate();

    TotpFactor::query()->where('identity_id', $identity->id)->delete();

    expect(app(ChoosesSecondFactor::class)->offersRecovery())->toBeFalse()
        ->and(app(VerifiesRecoveryCodes::class)->isEnrolled())->toBeTrue();
});

it('answers the remaining count only to a session that has earned it', function (): void {
    [$identity] = $this->totpEnrolled();

    $this->recoveryCreate();

    $landing = app(ChoosesSecondFactor::class);

    expect($landing->recoveryCodesRemaining())->toBe(RecoveryCode::SET_SIZE);

    // A password-only session: null, not zero. Zero is a fact about the account,
    // and a password alone does not entitle anybody to it.
    $this->post('http://ots.test/sign-out');
    $this->totpSignIn();

    expect(app(ChoosesSecondFactor::class)->recoveryCodesRemaining())->toBeNull();

    // A stale session: null as well, and that one is load bearing — a reset
    // deletes the codes and raises the version together, so a caller reading zero
    // would mistake a reset account for one that merely needs a new set.
    $this->travel(60)->seconds();
    $this->post('http://ots.test/sign-in/totp', ['code' => $this->totpCode($this->totpSecret((int) $identity->id))])
        ->assertOk();

    expect(app(ChoosesSecondFactor::class)->recoveryCodesRemaining())->toBe(RecoveryCode::SET_SIZE);

    $this->staleByPasswordChange((int) $identity->id);

    expect(app(ChoosesSecondFactor::class)->recoveryCodesRemaining())->toBeNull();
});

it('names the number on the second-factor page at three and below', function (int $keep, bool $named): void {
    [$identity] = $this->totpEnrolled();

    $this->recoveryCreate();

    $this->spendAllRecoveryCodesBut((int) $identity->id, $keep);

    $response = $this->get('http://ots.test/sign-in/second-factor');

    $response->assertOk();

    $named
        ? $response->assertSee($keep.' recovery '.($keep === 1 ? 'code' : 'codes').' left')
        : $response->assertDontSee('recovery codes left');
})->with([
    'four left' => [4, false],
    'three left' => [3, true],
    'one left' => [1, true],
]);

it('offers a replacement only after a strong pass, and with codes left', function (): void {
    [$identity] = $this->totpEnrolled();

    $codes = $this->recoveryCreate();

    // Passed with an authenticator code, with ten codes left: the control is
    // there, and without it there would be no way to reach a replacement at all
    // while a set still has unused codes.
    $this->get('http://ots.test/sign-in/second-factor')
        ->assertOk()
        ->assertSee('Replace recovery codes');

    expect(app(VerifiesRecoveryCodes::class)->mayReplace())->toBeTrue();

    // Passed with a recovery code instead: no replacement while unused codes
    // remain, because one stolen code must not be a path to ten fresh ones
    // (decision 0023 section 5).
    $this->post('http://ots.test/sign-out');
    $this->totpSignIn();

    $this->post('http://ots.test/sign-in/recovery', ['code' => $codes[0]])->assertOk();

    $this->get('http://ots.test/sign-in/second-factor')
        ->assertOk()
        ->assertDontSee('Replace recovery codes');

    expect(app(VerifiesRecoveryCodes::class)->mayReplace())->toBeFalse()
        ->and($this->unusedRecoveryCodes((int) $identity->id))->toBe(RecoveryCode::SET_SIZE - 1);

    // And the server refuses it too, not only the page: the rule is re-checked
    // under a lock on the identity row.
    expect(app(VerifiesRecoveryCodes::class)->createCodes())->toBeNull()
        ->and($this->unusedRecoveryCodes((int) $identity->id))->toBe(RecoveryCode::SET_SIZE - 1);
});

it('lets a recovery pass create a set once the last code is spent', function (): void {
    // The other half of decision 0023 section 5: with none left, any pass will do,
    // including one earned with the last code. The alternative is a lockout
    // created by the rule that exists to prevent lockouts.
    [$identity] = $this->totpEnrolled();

    $codes = $this->recoveryCreate();

    $this->spendAllRecoveryCodesBut((int) $identity->id, 1);

    $last = collect($this->recoveryCodeRows((int) $identity->id))
        ->first(static fn (object $row): bool => $row->used_at === null);

    $remaining = collect($codes)->first(
        fn (string $code): bool => $this->selectorOf($code) === (is_string($last?->selector) ? $last->selector : ''),
    );

    $this->post('http://ots.test/sign-out');
    $this->totpSignIn();

    $this->post('http://ots.test/sign-in/recovery', ['code' => (string) $remaining])->assertOk();

    expect($this->unusedRecoveryCodes((int) $identity->id))->toBe(0);

    $created = $this->recoveryCreate();

    expect($created)->toHaveCount(RecoveryCode::SET_SIZE)
        ->and($this->unusedRecoveryCodes((int) $identity->id))->toBe(RecoveryCode::SET_SIZE);
});

it('shows the create control, and no Continue, when there are no codes', function (): void {
    $this->totpEnrolled();

    $this->get('http://ots.test/sign-in/second-factor')
        ->assertOk()
        ->assertSee('Create recovery codes')
        ->assertSee('signing in is not finished until they exist')
        ->assertDontSee('>Continue<', escape: false);
});

it('offers authenticator enrolment after a recovery pass', function (): void {
    // Point 10 of the task, and the reason the recovery destination exists: a
    // passkey-only account on an installation that has switched passkeys off gets
    // in with a code and can then add the one factor it is able to use.
    $this->enablePasskeys();

    [$identityId] = $this->passkeyEnrolled();

    $codes = $this->recoveryCreate();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');

    $this->enablePasskeys(false);

    $this->post(self::PASSKEY_ORIGIN.'/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => self::PASSWORD,
    ])->assertRedirect('/sign-in/recovery');

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/recovery', ['code' => $codes[0]])
        ->assertOk()
        ->assertSee('Set up an authenticator app');

    // And it can really be done, from this session, because it passed a factor.
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/totp/enrol')->assertOk();

    $secret = $this->totpSecret($identityId);

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/totp/enrol', ['code' => $this->totpCode($secret)])->assertOk();

    expect(TotpFactor::query()->where('identity_id', $identityId)->first()?->isConfirmed())->toBeTrue();
});

it('answers as though there were nothing to recover with no pending session', function (): void {
    $this->enablePasskeys();

    $landing = app(ChoosesSecondFactor::class);

    expect($landing->destination())->toBe(ChoosesSecondFactor::DESTINATION_ENROL_TOTP)
        ->and($landing->offersRecovery())->toBeFalse()
        ->and($landing->recoveryCodesRemaining())->toBeNull()
        ->and(app(VerifiesRecoveryCodes::class)->isEnrolled())->toBeFalse()
        ->and(app(VerifiesRecoveryCodes::class)->mayReplace())->toBeFalse()
        ->and(session()->has(PendingSecondFactor::IDENTITY_KEY))->toBeFalse();
});
