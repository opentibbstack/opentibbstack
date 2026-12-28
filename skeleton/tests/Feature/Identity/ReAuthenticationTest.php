<?php

declare(strict_types=1);

use App\Http\Controllers\Auth\ReAuthenticateController;
use OpenTibbStack\Core\Encryption\Totp;
use OpenTibbStack\Core\Identity\RecentFactor;
use OpenTibbStack\Core\Identity\RequireRecentFactor;
use OpenTibbStack\Core\Identity\VerifyPasskey;
use OpenTibbStack\Core\Identity\VerifyTotp;
use Tests\Support\PasskeyAuthenticator;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\StampsSessions;
use Tests\Support\TotpFixtures;

/*
 * Confirming it is you, with a real code and a real assertion (MASTERPLAN Phase 2
 * deliverable 13, decision 0026 section 13, task T17 PR B).
 *
 * Every attempt goes through the real screens against a credential that was
 * really enrolled, so what is proved is the surface a person meets rather than a
 * service called directly.
 *
 * The middleware is `ReAuthenticationGateTest`'s, the entries are
 * `ReAuthenticationAuditTest`'s, and the races are `ReAuthenticationRaceTest`'s.
 */

uses(
    RollsBackLandlordRows::class,
    TotpFixtures::class,
    RecoveryFixtures::class,
    PasskeyFixtures::class,
    StampsSessions::class,
);

it('accepts a code and sends the person back to the account page', function (): void {
    [, $secret] = $this->totpSignedIn();

    // The sign-in has just spent the current step, so the next code is the first
    // one this screen can accept — which is the thing the page says before
    // anybody types.
    $this->travel(2 * Totp::PERIOD)->seconds();

    $this->post(self::HOST.'/re-authenticate', ['code' => $this->totpCode($secret)])
        ->assertStatus(303)
        ->assertRedirect(route('ots.account', [], false));
});

it('refuses the code that just signed somebody in', function (): void {
    // Single use is a property of the factor row and not of the screen that
    // asked: the same `identity_totp.last_step` column the sign-in spends is the
    // one this compares against.
    [, $secret] = $this->totpSignedIn();

    $this->post(self::HOST.'/re-authenticate', ['code' => $this->totpCode($secret)])
        ->assertStatus(422)
        ->assertSee(ReAuthenticateController::REFUSAL);
});

it('refuses a code once and then accepts the next one', function (): void {
    // The other half of single use: a code spent by a confirmation is spent for
    // the confirmation after it too, and the step after is usable.
    [, $secret] = $this->totpSignedIn();

    $this->travel(2 * Totp::PERIOD)->seconds();

    $this->post(self::HOST.'/re-authenticate', ['code' => $this->totpCode($secret)])->assertStatus(303);

    $this->post(self::HOST.'/re-authenticate', ['code' => $this->totpCode($secret)])->assertStatus(422);

    $this->travel(2 * Totp::PERIOD)->seconds();

    $this->post(self::HOST.'/re-authenticate', ['code' => $this->totpCode($secret)])->assertStatus(303);
});

it('answers every refused code with the same sentence', function (string $case, string $code): void {
    [, $secret] = $this->totpSignedIn();

    $this->travel(2 * Totp::PERIOD)->seconds();

    $submitted = $code === 'wrong' ? $this->totpCode($secret, 3) : $code;

    $this->post(self::HOST.'/re-authenticate', ['code' => $submitted])
        ->assertStatus(422)
        ->assertSee(ReAuthenticateController::REFUSAL);

    expect($case)->toBeString();
})->with([
    ['a wrong code', 'wrong'],
    ['a value that is not six digits', 'abcdef'],
    ['an empty value', ''],
    ['too many digits', '1234567'],
]);

it('records the pass only when the code was accepted', function (): void {
    [, $secret] = $this->totpSignedIn();

    $this->travel(2 * Totp::PERIOD)->seconds();

    $this->post(self::HOST.'/re-authenticate', ['code' => $this->totpCode($secret, 3)])->assertStatus(422);

    // The pass is still the sign-in's, dated when that factor was checked, so a
    // refused attempt cannot extend anything.
    $before = session()->get(RecentFactor::AT_KEY);

    $this->post(self::HOST.'/re-authenticate', ['code' => $this->totpCode($secret)])->assertStatus(303);

    expect(session()->get(RecentFactor::AT_KEY))->toBeGreaterThan($before)
        ->and(session()->get(RecentFactor::METHOD_KEY))->toBe(VerifyTotp::SECOND_FACTOR);
});

it('never moves the session stamps', function (): void {
    // Decision 0026 section 13: a re-authentication opens, ends and extends
    // nothing. `ots.session_started_at` and `ots.session_version` are untouched;
    // the idle stamp moves because a request was made, as it does on any page.
    [, $secret] = $this->totpSignedIn();

    $before = $this->sessionStamps();

    $this->travel(2 * Totp::PERIOD)->seconds();

    $this->post(self::HOST.'/re-authenticate', ['code' => $this->totpCode($secret)])->assertStatus(303);

    $after = $this->sessionStamps();

    expect($after['started_at'])->toBe($before['started_at'])
        ->and($after['version'])->toBe($before['version']);
});

it('offers the code form to an account that holds a confirmed authenticator factor', function (): void {
    $this->totpSignedIn();

    $this->get(self::HOST.'/re-authenticate')
        ->assertOk()
        ->assertSee('Confirm it is you')
        ->assertSee(RequireRecentFactor::MESSAGE)
        ->assertSee('Use your authenticator app')
        ->assertSee('Each code can be used once')
        ->assertHeader('Cache-Control', ReAuthenticateController::NO_STORE);
});

it('offers no passkey control when passkeys are switched off', function (): void {
    $this->totpSignedIn();

    $this->get(self::HOST.'/re-authenticate')
        ->assertOk()
        ->assertDontSee('Use your passkey')
        ->assertDontSee('ots-passkey-options');
});

it('offers the passkey control on the canonical host, and accepts an assertion', function (): void {
    $this->enablePasskeys();

    [$identityId, $authenticator] = $this->passkeyEnrolled();

    // Finish the sign-in the passkey opened, which needs a set of recovery codes
    // like any other (decision 0023 section 4).
    $this->post(self::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post(self::PASSKEY_ORIGIN.'/sign-in/continue')
        ->assertRedirect(route('ots.account', [], false));

    $this->get(self::PASSKEY_ORIGIN.'/re-authenticate')
        ->assertOk()
        ->assertSee('Use your passkey')
        ->assertSee('ots-passkey-options', escape: false);

    $this->postJson(self::PASSKEY_ORIGIN.'/re-authenticate/passkey', [
        'response' => $authenticator->assert(
            $this->recentChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
            signCount: 9,
            userHandle: (string) $identityId,
        ),
    ])->assertOk()->assertExactJson([
        'ok' => true,
        'redirect' => route('ots.account', absolute: false),
    ]);

    expect(session()->get(RecentFactor::METHOD_KEY))->toBe(VerifyPasskey::SECOND_FACTOR)
        ->and(session()->get(RecentFactor::IDENTITY_KEY))->toBe($identityId);
});

it('answers every refused assertion with the same body', function (string $case, string $response): void {
    $this->enablePasskeys();

    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post(self::PASSKEY_ORIGIN.'/sign-in/continue');

    $this->get(self::PASSKEY_ORIGIN.'/re-authenticate')->assertOk();

    $body = $response === 'another challenge'
        ? $authenticator->assert(
            'a challenge this session never issued',
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
            signCount: 9,
            userHandle: (string) $identityId,
        )
        : $response;

    $this->postJson(self::PASSKEY_ORIGIN.'/re-authenticate/passkey', ['response' => $body])
        ->assertStatus(422)
        ->assertExactJson(['ok' => false, 'message' => ReAuthenticateController::PASSKEY_REFUSAL]);

    expect($case)->toBeString()
        ->and(session()->get(RecentFactor::METHOD_KEY))->toBe(VerifyPasskey::SECOND_FACTOR);
})->with([
    ['an assertion over a challenge nobody issued', 'another challenge'],
    ['a body that is not a ceremony response', '{"id":"nope"}'],
    ['an empty body', ''],
]);

it('refuses an oversized ceremony body', function (): void {
    $this->enablePasskeys();

    $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post(self::PASSKEY_ORIGIN.'/sign-in/continue');

    $this->get(self::PASSKEY_ORIGIN.'/re-authenticate')->assertOk();

    $this->postJson(self::PASSKEY_ORIGIN.'/re-authenticate/passkey', [
        'response' => str_repeat('a', VerifyPasskey::MAX_RESPONSE_BYTES + 1),
    ])->assertStatus(422);
});

it('answers the neutral page on the passkey POST when passkeys are off', function (): void {
    // The same rule the four sign-in passkey routes have: "the route refuses
    // here" is never a different answer from "the route does not exist here".
    $this->totpSignedIn();

    $this->postJson(self::HOST.'/re-authenticate/passkey', ['response' => '{}'])->assertNotFound();
});

it('tells somebody with no usable factor here to ask an operator', function (): void {
    // A passkey and nothing else, on an installation that has switched passkeys
    // off. Only an operator can help, through `ots:reset-identity-factors`, and
    // the sentence names no feature switch.
    $this->enablePasskeys();

    $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post(self::PASSKEY_ORIGIN.'/sign-in/continue');

    $this->enablePasskeys(false);

    $this->get(self::PASSKEY_ORIGIN.'/re-authenticate')
        ->assertOk()
        ->assertSee('neither available here')
        ->assertDontSee('Use your authenticator app')
        ->assertDontSee('Use your passkey');
});

it('tells somebody on the wrong central host where their passkey works', function (): void {
    // The other dead end, and decision 0021 keeps the two apart deliberately:
    // this one the person can act on, by opening the canonical host.
    $this->enablePasskeys();

    $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post(self::PASSKEY_ORIGIN.'/sign-in/continue');

    // The same account, signed in on the other central host in the configured
    // list, where no ceremony can run.
    $this->get(self::HOST.'/re-authenticate')
        ->assertOk()
        // The canonical host is named, which is the half the person can act on,
        // and neither of the other two answers is rendered.
        ->assertSee('which only works at '.self::PASSKEY_HOST)
        ->assertDontSee('neither available here')
        ->assertDontSee('Use your authenticator app');
});

it('always offers the sign-out control', function (): void {
    // Decision 0026 section 11: the safety action is never behind a recent
    // factor, and offering it here is what makes it reachable to somebody who
    // cannot confirm at all.
    $this->totpSignedIn();

    $this->get(self::HOST.'/re-authenticate')
        ->assertOk()
        ->assertSee(route('ots.sign-out'), escape: false)
        ->assertSee('Sign out');
});

it('names no practice, no account and no address', function (): void {
    [$identity] = $this->totpSignedIn();

    $content = (string) $this->get(self::HOST.'/re-authenticate')->getContent();

    expect($content)->not->toContain('@example.invalid')
        ->and($content)->not->toContain('identity:'.$identity->getKey());
});

it('still serves the page to somebody who has just confirmed', function (): void {
    // No second shape of answer for a case nothing here is a capability for, and
    // a fresh pass is never worse than a stale one.
    [, $secret] = $this->totpSignedIn();

    $this->travel(2 * Totp::PERIOD)->seconds();

    $this->post(self::HOST.'/re-authenticate', ['code' => $this->totpCode($secret)])->assertStatus(303);

    $this->get(self::HOST.'/re-authenticate')->assertOk()->assertSee('Confirm it is you');
});

it('builds one authenticator from one enrolment', function (): void {
    // The probe for the passkey assertions above: the fixture really does make an
    // authenticator that holds a credential, so a passing assertion is not a
    // passing nothing.
    $this->enablePasskeys();

    [$identityId, $authenticator] = $this->passkeyEnrolled();

    expect($authenticator)->toBeInstanceOf(PasskeyAuthenticator::class)
        ->and($this->passkeys($identityId))->toHaveCount(1);
});
