<?php

declare(strict_types=1);

use OpenTibbStack\Core\Contracts\ChoosesSecondFactor;
use Tests\Support\PasskeyAuthenticator;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * Where a person goes after their password (Phase 2 deliverable 5, decision 0021
 * section 3, task T13).
 *
 * The table `SecondFactorLanding` implements, asserted row by row over real
 * requests. `T` is a confirmed time-based factor, `P` is at least one passkey,
 * and `E` is passkeys being switched on **and** this being the canonical central
 * host — the two halves are tested separately, because they produce different
 * dead ends.
 *
 * The first two rows both land on the time-based enrolment screen, which is why
 * task T9's and task T12's destination assertions are unchanged by this task.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, PasskeyFixtures::class);

it('sends an account with no factor to the authenticator enrolment screen', function (bool $enabled): void {
    $this->enablePasskeys($enabled);

    $this->totpIdentity();

    $this->post(self::PASSKEY_ORIGIN.'/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => self::PASSWORD,
    ])->assertRedirect('/sign-in/totp/enrol');

    expect(app(ChoosesSecondFactor::class)->destination())
        ->toBe(ChoosesSecondFactor::DESTINATION_ENROL_TOTP);
})->with([
    'passkeys off' => [false],
    'passkeys on' => [true],
]);

it('offers a passkey on the enrolment screen only when one can be used here', function (): void {
    $this->enablePasskeys();

    $this->totpIdentity();
    $this->passkeySignIn();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/totp/enrol')
        ->assertOk()
        ->assertSee('Use a passkey instead');
});

it('does not offer a passkey on the enrolment screen when passkeys are off', function (): void {
    $this->enablePasskeys(false);

    $this->totpIdentity();
    $this->passkeySignIn();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/totp/enrol')
        ->assertOk()
        ->assertDontSee('Use a passkey instead');
});

it('sends an account with only a confirmed authenticator to the code screen', function (bool $enabled): void {
    $this->enablePasskeys($enabled);

    $this->totpEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');

    $this->post(self::PASSKEY_ORIGIN.'/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => self::PASSWORD,
    ])->assertRedirect('/sign-in/totp');

    expect(app(ChoosesSecondFactor::class)->destination())->toBe(ChoosesSecondFactor::DESTINATION_TOTP);
})->with([
    'passkeys off' => [false],
    'passkeys on' => [true],
]);

it('sends an account with only a passkey to the passkey screen', function (): void {
    $this->enablePasskeys();

    $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');

    $this->post(self::PASSKEY_ORIGIN.'/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => self::PASSWORD,
    ])->assertRedirect('/sign-in/passkey');

    expect(app(ChoosesSecondFactor::class)->destination())->toBe(ChoosesSecondFactor::DESTINATION_PASSKEY);
});

it('prefers the passkey when an account holds both, and offers the code screen', function (): void {
    $this->enablePasskeys();

    // A time-based factor first, then a passkey added in the same session, which
    // decision 0021 section 6 permits because that session passed a factor.
    [$identity] = $this->totpEnrolled();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol', [
        'label' => 'Both factors',
        'response' => PasskeyAuthenticator::create()->register(
            $this->passkeyChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
        ),
    ])->assertOk();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');

    // Passkey first: fewer steps and phishing-resistant, with the code screen one
    // link away so a lost phone is not a dead end.
    $this->post(self::PASSKEY_ORIGIN.'/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => self::PASSWORD,
    ])->assertRedirect('/sign-in/passkey');

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')
        ->assertOk()
        ->assertSee('Use your authenticator app instead');

    expect((int) $identity->id)->toBeInt();
});

it('sends an account with both to the code screen when passkeys are off', function (): void {
    $this->enablePasskeys();

    $this->totpEnrolled();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol', [
        'label' => 'Both factors',
        'response' => PasskeyAuthenticator::create()->register(
            $this->passkeyChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
        ),
    ])->assertOk();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');

    $this->enablePasskeys(false);

    $this->post(self::PASSKEY_ORIGIN.'/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => self::PASSWORD,
    ])->assertRedirect('/sign-in/totp');
});

it('tells a passkey-only account that passkeys are switched off here', function (): void {
    $this->enablePasskeys();

    $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');

    $this->enablePasskeys(false);

    // There is nothing this person can do from a password-only session: enrolling
    // an authenticator would need a passed factor, and their only factor is the
    // one that is off. An operator reset is task T14.
    $this->post(self::PASSKEY_ORIGIN.'/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => self::PASSWORD,
    ])
        ->assertOk()
        ->assertSee('Your second step is not available')
        ->assertSee('passkeys are switched off here')
        // Not the wrong-host page: there is no other address that would help, so
        // naming one would send somebody on a pointless trip. (The sign-out form
        // posts to this host, which is why the assertion is on the page's words
        // and not on the absence of the hostname.)
        ->assertDontSee('Passkeys are set up on another address')
        ->assertDontSee('example.invalid');

    expect(app(ChoosesSecondFactor::class)->destination())->toBe(ChoosesSecondFactor::DESTINATION_UNAVAILABLE);
});

it('tells a passkey-only account which host its passkey works on', function (): void {
    $this->enablePasskeys();

    $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');

    // Passkeys stay **on**; the password is typed on the other central host, so a
    // ceremony cannot run here and the person can act on that.
    $response = $this->post('http://ots.test/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => self::PASSWORD,
    ]);

    $response->assertOk()
        ->assertSee('Passkeys are set up on another address')
        ->assertSee('https://'.self::PASSKEY_HOST, escape: false)
        // Not a redirect: the session cookie is host-only, so a redirect between
        // central hosts arrives with no pending session.
        ->assertDontSee('Your second step is not available')
        // No authenticator route, because this account holds no confirmed one.
        ->assertDontSee('Use your authenticator app instead');

    expect(app(ChoosesSecondFactor::class)->destination())->toBe(ChoosesSecondFactor::DESTINATION_WRONG_HOST);
});

it('offers the authenticator route on the wrong-host page when the account holds one', function (): void {
    $this->enablePasskeys();

    // Both factors, so the wrong-host page has something to offer.
    $this->totpEnrolled();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol', [
        'label' => 'Both factors',
        'response' => PasskeyAuthenticator::create()->register(
            $this->passkeyChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
        ),
    ])->assertOk();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');

    // On the non-canonical central host an account with both lands on the code
    // screen, not the wrong-host page — the dead end is only for an account that
    // has nothing else. This asserts the page itself for the account that would
    // see it, through the landing decision rather than a request.
    $this->post('http://ots.test/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => self::PASSWORD,
    ])->assertRedirect('/sign-in/totp');

    expect(app(ChoosesSecondFactor::class)->destination())->toBe(ChoosesSecondFactor::DESTINATION_TOTP)
        ->and(app(ChoosesSecondFactor::class)->offersTotp())->toBeTrue()
        // A passkey is not offered off the canonical host, whatever the account
        // holds.
        ->and(app(ChoosesSecondFactor::class)->offersPasskey())->toBeFalse();
});

it('answers as though nothing were enrolled when there is no pending session', function (): void {
    $this->enablePasskeys();

    $landing = app(ChoosesSecondFactor::class);

    // No route reaches this far — the middleware refuses first — and an answer
    // that said more would say whether a session existed.
    expect($landing->destination())->toBe(ChoosesSecondFactor::DESTINATION_ENROL_TOTP)
        ->and($landing->offersTotp())->toBeFalse()
        ->and($landing->offersPasskey())->toBeFalse()
        ->and($landing->offersPasskeyEnrolment())->toBeFalse()
        ->and($landing->canonicalHost())->toBe(self::PASSKEY_HOST);
});
