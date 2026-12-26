<?php

declare(strict_types=1);

use OpenTibbStack\Core\Contracts\VerifiesPasskeys;
use OpenTibbStack\Core\Contracts\VerifiesSecondFactor;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\SecondFactorEnrolment;
use OpenTibbStack\Core\Identity\TotpFactor;
use OpenTibbStack\Core\Identity\VerifyPasskey;
use OpenTibbStack\Core\Identity\VerifyTotp;
use Tests\Support\PasskeyAuthenticator;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * Who may enrol a second factor (Phase 2 deliverable 5, decision 0021 section 6,
 * task T13).
 *
 * The rule, in one class both factor services ask: an account may gain a factor
 * only if it holds **none of either kind**, or if **this** pending session has
 * already passed one.
 *
 * What it closes, and this is the whole point of the file: until task T13 each
 * factor guarded only its own kind. A password holder could add a passkey to an
 * account already protected by an authenticator app, or an authenticator app to
 * an account protected by a passkey — a second factor added by somebody who only
 * ever proved the first. Both directions are tested, and so is the pass binding
 * that stops a pass earned as one identity from travelling into another's
 * sign-in.
 *
 * Task T14 narrowed one thing this file asserts, and the case below for it is
 * unchanged: decision 0021 section 6 said an unconfirmed time-based enrolment
 * "may always be finished", and from task T14 it may be finished only while this
 * same rule still permits it (decision 0023 section 8). The account in
 * "lets an abandoned authenticator enrolment be finished" holds no confirmed
 * factor throughout, so the rule permits it and the assertion stands. What the
 * narrowing closes — an abandoned setup finished by a password holder after a
 * passkey had protected the account — is in `EnrolmentRaceTest`, along with the
 * lock the enrolment screen now takes.
 *
 * Audit assertions count after $this->landlordAuditBaseline.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, PasskeyFixtures::class);

beforeEach(function (): void {
    $this->enablePasskeys();
});

it('lets an account with no factor at all enrol either kind', function (): void {
    $identity = $this->totpIdentity();
    $this->passkeySignIn();

    expect(app(SecondFactorEnrolment::class)->permits((int) $identity->id))->toBeTrue()
        ->and(app(VerifiesSecondFactor::class)->beginEnrolment())->not->toBeNull()
        ->and(app(VerifiesPasskeys::class)->enrolmentOptions())->not->toBeNull();
});

it('refuses a passkey for an account that already holds a confirmed authenticator', function (): void {
    // Enrol and confirm a time-based factor, then start a **fresh** sign-in, which
    // is a password-only session.
    [$identity] = $this->totpEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');
    $this->passkeySignIn();

    expect(app(SecondFactorEnrolment::class)->permits((int) $identity->id))->toBeFalse()
        ->and(app(VerifiesPasskeys::class)->enrolmentOptions())->toBeNull();

    // And over a real request: the screen does not render and nothing is stored.
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertRedirect('/sign-in/totp');

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol', [
        'label' => 'Sneaky key',
        'response' => PasskeyAuthenticator::create()->register(
            random_bytes(32),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
        ),
    ])->assertStatus(422);

    expect($this->passkeys((int) $identity->id))->toBe([]);
});

it('refuses an authenticator for an account that already holds a passkey', function (): void {
    [$identityId] = $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');
    $this->passkeySignIn();

    expect(app(SecondFactorEnrolment::class)->permits($identityId))->toBeFalse()
        ->and(app(VerifiesSecondFactor::class)->beginEnrolment())->toBeNull()
        // No secret was shown, so no row was created.
        ->and(TotpFactor::query()->where('identity_id', $identityId)->first())->toBeNull();

    // Over a real request, and **not** into a redirect loop: the enrol screen
    // sends the person to the passkey screen, which is what their account can
    // actually use.
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/totp/enrol')->assertRedirect('/sign-in/passkey');

    expect(TotpFactor::query()->where('identity_id', $identityId)->first())->toBeNull();
});

it('lets a session that has passed a factor add the other kind', function (): void {
    // Passed a time-based factor in this very session, so adding a passkey is the
    // account holder adding one.
    [$identity] = $this->totpEnrolled();

    expect(session()->get(PendingSecondFactor::SECOND_FACTOR_METHOD_KEY))->toBe(VerifyTotp::SECOND_FACTOR)
        ->and(app(SecondFactorEnrolment::class)->permits((int) $identity->id))->toBeTrue();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk()->assertSee('Add a passkey');

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol', [
        'label' => 'Added after a code',
        'response' => PasskeyAuthenticator::create()->register(
            $this->passkeyChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
        ),
    ])->assertOk();

    expect($this->passkeys((int) $identity->id))->toHaveCount(1)
        ->and(session()->get(PendingSecondFactor::SECOND_FACTOR_METHOD_KEY))->toBe(VerifyPasskey::SECOND_FACTOR);
});

it('lets a session that has passed a passkey add an authenticator', function (): void {
    [$identityId] = $this->passkeyEnrolled();

    // The registration itself was a pass, so the other direction opens too.
    expect(session()->get(PendingSecondFactor::SECOND_FACTOR_METHOD_KEY))->toBe(VerifyPasskey::SECOND_FACTOR)
        ->and(app(SecondFactorEnrolment::class)->permits($identityId))->toBeTrue();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/totp/enrol')->assertOk()->assertSee('Set up your authenticator');

    expect(TotpFactor::query()->where('identity_id', $identityId)->first())->not->toBeNull();
});

it('lets an abandoned authenticator enrolment be finished', function (): void {
    $identity = $this->totpIdentity();
    $this->passkeySignIn();

    // A secret shown and never confirmed confers nothing, so it is not a factor
    // and it does not close the door on finishing its own setup.
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/totp/enrol')->assertOk();

    $secret = $this->totpSecret((int) $identity->id);

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');
    $this->passkeySignIn();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/totp/enrol')->assertOk();

    expect($this->totpSecret((int) $identity->id))->toBe($secret);

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/totp/enrol', ['code' => $this->totpCode($secret)])->assertOk();

    expect($this->totpFactor((int) $identity->id)?->isConfirmed())->toBeTrue();
});

it('ignores a pass that expired with its pending session', function (): void {
    [$identity] = $this->totpEnrolled();

    // The pass is real, but the window is ten minutes from the password and the
    // pass is only read while the session is still pending.
    $this->travel(PendingSecondFactor::WINDOW_SECONDS + 1)->seconds();

    expect(app(SecondFactorEnrolment::class)->permits((int) $identity->id))->toBeFalse()
        ->and(app(VerifiesPasskeys::class)->enrolmentOptions())->toBeNull();
});

it('ignores a pass earned by another identity in the same browser', function (): void {
    // The hole amendment 1 closes, and it was real in merged task T12 code:
    // Session::regenerate() keeps the data, so without this the pass below would
    // have survived into the next sign-in and let somebody add a second factor to
    // an account whose password alone they had.
    [$first] = $this->totpEnrolled('first');

    expect(session()->get(PendingSecondFactor::SECOND_FACTOR_IDENTITY_KEY))->toBe((int) $first->id);

    // A second account, with a confirmed passkey, signing in on the same browser.
    [$secondId] = $this->passkeyEnrolled('second');

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');
    $this->passkeySignIn('second');

    expect(session()->get(PendingSecondFactor::IDENTITY_KEY))->toBe($secondId)
        // Cleared by begin(), and would not be honoured even if it had survived.
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeFalse()
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_IDENTITY_KEY))->toBeFalse()
        ->and(app(SecondFactorEnrolment::class)->permits($secondId))->toBeFalse()
        ->and(app(VerifiesSecondFactor::class)->beginEnrolment())->toBeNull();
});

it('ignores a pass whose identity key names somebody else', function (): void {
    // The second lock on the same door: begin() forgets the keys, and the reader
    // refuses a pass that does not name the pending identity even if one is
    // present. Written by hand, because nothing in the application can produce it.
    $identity = $this->totpIdentity();
    $other = $this->totpIdentity('other');

    $this->passkeySignIn();

    session([
        PendingSecondFactor::SECOND_FACTOR_KEY => now()->getTimestamp(),
        PendingSecondFactor::SECOND_FACTOR_METHOD_KEY => VerifyTotp::SECOND_FACTOR,
        PendingSecondFactor::SECOND_FACTOR_IDENTITY_KEY => (int) $other->id,
    ]);

    $pending = app(PendingSecondFactor::class);

    expect($pending->identityId())->toBe((int) $identity->id)
        ->and($pending->secondFactorVerifiedAt())->toBeNull()
        ->and($pending->secondFactorMethod())->toBeNull();
});

it('reads a pass that does name the pending identity', function (): void {
    // The control for the two tests above: they assert on null, so without this
    // they could pass by reading a key nothing ever writes.
    [$identity] = $this->totpEnrolled();

    $pending = app(PendingSecondFactor::class);

    expect($pending->secondFactorVerifiedAt())->toBeInt()
        ->and($pending->secondFactorMethod())->toBe(VerifyTotp::SECOND_FACTOR)
        ->and(session()->get(PendingSecondFactor::SECOND_FACTOR_IDENTITY_KEY))->toBe((int) $identity->id);
});

it('clears a passkey challenge when a new sign-in begins', function (): void {
    $this->totpIdentity();
    $this->passkeySignIn();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();

    expect($this->passkeyChallenge())->not->toBe('');

    // A challenge belongs to the sign-in that issued it, like the pass.
    $this->passkeySignIn();

    expect($this->passkeyChallenge())->toBe('')
        ->and($this->passkeyChallengePurpose())->toBeNull();
});
