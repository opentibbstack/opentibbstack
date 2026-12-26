<?php

declare(strict_types=1);

use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\VerifyPasskey;
use Tests\Support\PasskeyAuthenticator;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * The challenge (Phase 2 deliverable 5, decision 0021 section 5, task T13).
 *
 * Four rules:
 *
 *  - 32 bytes from the CSPRNG, issued per page load;
 *  - single use, and **consumed before verification**, so a failed ceremony
 *    leaves nothing to grind signatures against;
 *  - stored with its purpose, and one issued for `create` is refused at the
 *    assertion route and the other way round;
 *  - five minutes, measured by the server; the browser's `timeout` hint is
 *    advisory and says the same figure.
 *
 * One challenge per session: each page load replaces the previous one, so a
 * second tab invalidates the first. That is the documented trade — a per-tab
 * store would mean a tab identifier from the client deciding which challenge is
 * valid, which is the kind of claim AGENTS.md rule 17 refuses.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, PasskeyFixtures::class);

beforeEach(function (): void {
    $this->enablePasskeys();
});

it('issues a different challenge on every page load, and keeps only the last', function (): void {
    [$identityId] = $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');
    $this->passkeySignIn();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')->assertOk();
    $first = $this->passkeyChallenge();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')->assertOk();
    $second = $this->passkeyChallenge();

    expect(strlen($first))->toBe(32)
        ->and(strlen($second))->toBe(32)
        ->and($second)->not->toBe($first)
        ->and($identityId)->toBeInt();
});

it('refuses the first tab’s challenge once a second tab has loaded', function (): void {
    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');
    $this->passkeySignIn();

    // Tab one loads and its challenge is captured.
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')->assertOk();
    $firstTab = $this->passkeyChallenge();

    // Tab two loads and replaces it.
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')->assertOk();

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey', [
        'response' => $authenticator->assert(
            $firstTab,
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
            signCount: 4,
            userHandle: (string) $identityId,
        ),
    ])->assertStatus(422);

    expect($this->passkeys($identityId)[0]->sign_count)->toBe(0);
});

it('consumes the challenge even when the ceremony fails', function (): void {
    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');
    $this->passkeySignIn();
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')->assertOk();

    $challenge = $this->passkeyChallenge();

    // A failure first: wrong origin.
    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey', [
        'response' => $authenticator->assert(
            $challenge, self::PASSKEY_HOST, 'https://evil.example.invalid', 4, (string) $identityId,
        ),
    ])->assertStatus(422);

    // The challenge is gone, so a correct ceremony with the same challenge is
    // refused too. This is the point: a challenge left standing after a failure is
    // a challenge somebody can grind signatures against.
    expect($this->passkeyChallenge())->toBe('');

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey', [
        'response' => $authenticator->assert(
            $challenge, self::PASSKEY_HOST, self::PASSKEY_ORIGIN, 4, (string) $identityId,
        ),
    ])->assertStatus(422);

    expect($this->passkeys($identityId)[0]->sign_count)->toBe(0);
});

it('refuses a create challenge at the assertion route', function (): void {
    [$identityId, $authenticator] = $this->passkeyEnrolled();

    // This session has already passed a factor — it just registered the key — so
    // it may still enrol another (decision 0021 section 6), and the enrolment
    // screen therefore issues a fresh `create` challenge.
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();

    expect($this->passkeyChallengePurpose())->toBe(VerifyPasskey::PURPOSE_CREATE);

    // A correct assertion built on it is refused at the assertion route, as an
    // unknown challenge and with the same answer: the purpose is not reported.
    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey', [
        'response' => $authenticator->assert(
            $this->passkeyChallenge(), self::PASSKEY_HOST, self::PASSKEY_ORIGIN, 4, (string) $identityId,
        ),
    ])->assertStatus(422);

    expect($this->passkeys($identityId)[0]->sign_count)->toBe(0);
});

it('refuses a get challenge at the enrolment route', function (): void {
    $identity = $this->totpIdentity();
    $this->passkeySignIn();

    // Enrol one, so the assertion screen has something to offer, then take its
    // `get` challenge to the enrolment route.
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')->assertOk();

    $first = PasskeyAuthenticator::create();

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol', [
        'label' => 'First key',
        'response' => $first->register($this->passkeyChallenge(), self::PASSKEY_HOST, self::PASSKEY_ORIGIN),
    ])->assertOk();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')->assertOk();

    expect($this->passkeyChallengePurpose())->toBe(VerifyPasskey::PURPOSE_GET);

    $second = PasskeyAuthenticator::create();

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol', [
        'label' => 'Second key',
        'response' => $second->register($this->passkeyChallenge(), self::PASSKEY_HOST, self::PASSKEY_ORIGIN),
    ])->assertStatus(422);

    expect($this->passkeys((int) $identity->id))->toHaveCount(1);
});

it('refuses a challenge one second past five minutes', function (): void {
    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');
    $this->passkeySignIn();
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')->assertOk();

    $challenge = $this->passkeyChallenge();

    $this->travel(PendingSecondFactor::PASSKEY_CHALLENGE_SECONDS + 1)->seconds();

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey', [
        'response' => $authenticator->assert(
            $challenge, self::PASSKEY_HOST, self::PASSKEY_ORIGIN, 4, (string) $identityId,
        ),
    ])->assertStatus(422);

    expect($this->passkeys($identityId)[0]->sign_count)->toBe(0);
});

it('accepts a challenge at exactly five minutes', function (): void {
    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');
    $this->passkeySignIn();
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')->assertOk();

    $challenge = $this->passkeyChallenge();

    // Inclusive at the limit, like the pending window, so the boundary is a
    // decision rather than whichever comparison was typed.
    //
    // A test of its own and not a second half of the one above: the pending
    // window is ten minutes from the password, so two five-minute travels in one
    // test expire the session instead of the challenge, and the assertion would
    // then be about the wrong rule. (It is answered with the neutral page rather
    // than a redirect, because the request asks for JSON — which
    // PasskeyRouteAccessTest covers deliberately.)
    $this->travel(PendingSecondFactor::PASSKEY_CHALLENGE_SECONDS)->seconds();

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey', [
        'response' => $authenticator->assert(
            $challenge, self::PASSKEY_HOST, self::PASSKEY_ORIGIN, 6, (string) $identityId,
        ),
    ])->assertOk();

    expect($this->passkeys($identityId)[0]->sign_count)->toBe(6);
});

it('tells the browser the same five minutes', function (): void {
    $this->totpIdentity();
    $this->passkeySignIn();

    // Advisory and client-side, but it must not disagree with the server: an app
    // that gave up before the server did would look like a refusal.
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')
        ->assertOk()
        ->assertSee('"timeout":'.(PendingSecondFactor::PASSKEY_CHALLENGE_SECONDS * 1000), escape: false);
});

it('is five minutes, and says so in one place', function (): void {
    expect(PendingSecondFactor::PASSKEY_CHALLENGE_SECONDS)->toBe(300);
});
