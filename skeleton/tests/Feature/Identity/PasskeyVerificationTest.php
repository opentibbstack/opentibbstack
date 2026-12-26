<?php

declare(strict_types=1);

use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\VerifyPasskey;
use Tests\Support\PasskeyAuthenticator;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * Using a passkey at sign-in (Phase 2 deliverable 5, decision 0021, task T13).
 *
 * What this file proves: an enrolled account is sent to the passkey screen, a
 * correct assertion is accepted and marks the session, and each of the seven ways
 * a ceremony can be wrong is refused with the same answer.
 *
 * Every negative fixture flips exactly one field of a ceremony that would
 * otherwise verify, which is what makes it a test of that field rather than of a
 * broken request.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, PasskeyFixtures::class);

beforeEach(function (): void {
    $this->enablePasskeys();
});

it('sends an enrolled account to the passkey screen after its password', function (): void {
    [$identityId] = $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');

    $this->post(self::PASSKEY_ORIGIN.'/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => self::PASSWORD,
    ])->assertRedirect('/sign-in/passkey');

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')
        ->assertOk()
        ->assertSee('Use your passkey')
        ->assertSee('"ceremony":"get"', escape: false)
        // The one credential is offered, because the identity is known from the
        // session and a discoverable credential buys nothing here.
        ->assertSee('"allowCredentials"', escape: false)
        // Every sentence the browser half can render, and the button's second
        // label, are server constants on data attributes — the same three the
        // enrolment screen carries, because both ceremonies behave identically on
        // a browser-side failure and on a refused POST. The suite cannot run
        // JavaScript, so what is provable here is that the exact texts are in the
        // page.
        ->assertSee('data-refusal="That passkey was not accepted. Try again."', escape: false)
        ->assertSee(
            'data-browser-failure="Your browser did not finish the passkey step. Check that the address bar '
            .'shows a secure connection, then try again."',
            escape: false,
        )
        ->assertSee('data-retry="Try again"', escape: false)
        ->assertDontSee('example.invalid')
        ->assertDontSee('practice', escape: false);

    expect($this->passkeyChallengePurpose())->toBe(VerifyPasskey::PURPOSE_GET)
        ->and(session()->get(PendingSecondFactor::IDENTITY_KEY))->toBe($identityId)
        ->and($this->app->make('auth')->guard()->check())->toBeFalse();
});

it('accepts a correct assertion, advances the counter and marks the session', function (): void {
    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');
    $this->passkeySignIn();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')->assertOk();

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey', [
        'response' => $authenticator->assert(
            $this->passkeyChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
            signCount: 5,
            userHandle: (string) $identityId,
        ),
    ])->assertOk()->assertJson(['ok' => true, 'redirect' => '/sign-in/second-factor']);

    $factor = $this->passkeys($identityId)[0];

    expect($factor->sign_count)->toBe(5)
        ->and($factor->last_used_at)->not->toBeNull()
        ->and(session()->get(PendingSecondFactor::SECOND_FACTOR_METHOD_KEY))->toBe(VerifyPasskey::SECOND_FACTOR)
        ->and(session()->get(PendingSecondFactor::SECOND_FACTOR_IDENTITY_KEY))->toBe($identityId)
        // Still nobody is signed in: task T14 is the task that calls the guard.
        ->and($this->app->make('auth')->guard()->check())->toBeFalse();
});

it('lands on the done page, which says nobody is signed in yet', function (): void {
    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');
    $this->passkeySignIn();
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')->assertOk();

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey', [
        'response' => $authenticator->assert(
            $this->passkeyChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
            signCount: 2,
            userHandle: (string) $identityId,
        ),
    ])->assertOk();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/second-factor')
        ->assertOk()
        ->assertSee('Second step complete');
});

it('refuses a ceremony that is wrong in exactly one way', function (string $case, Closure $build): void {
    [$identityId, $authenticator] = $this->passkeyEnrolled();

    $before = $this->passkeys($identityId)[0]->sign_count;

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');
    $this->passkeySignIn();
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')->assertOk();

    $response = $build($authenticator, $this->passkeyChallenge(), $identityId);

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey', ['response' => $response])
        ->assertStatus(422)
        ->assertJson(['ok' => false]);

    expect($this->passkeys($identityId)[0]->sign_count)->toBe($before)
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeFalse()
        ->and($case)->toBeString();
})->with([
    // The origin is checked against configuration, exactly, with no subdomain
    // allowance (decision 0021 section 3).
    ['a wrong origin', fn (PasskeyAuthenticator $a, string $c, int $id): string => $a->assert(
        $c, 'auth.ots.test', 'https://evil.example.invalid', 3, (string) $id,
    )],
    ['a practice subdomain as the origin', fn (PasskeyAuthenticator $a, string $c, int $id): string => $a->assert(
        $c, 'auth.ots.test', 'https://demo.auth.ots.test', 3, (string) $id,
    )],
    ['http instead of https', fn (PasskeyAuthenticator $a, string $c, int $id): string => $a->assert(
        $c, 'auth.ots.test', 'http://auth.ots.test', 3, (string) $id,
    )],
    // The relying-party hash is what binds a credential to one host.
    ['a relying-party hash for another host', fn (PasskeyAuthenticator $a, string $c, int $id): string => $a->assert(
        $c, 'auth.ots.test', 'https://auth.ots.test', 3, (string) $id,
        rpIdHashOverride: hash('sha256', 'ots.test', true),
    )],
    ['a challenge that was never issued', fn (PasskeyAuthenticator $a, string $c, int $id): string => $a->assert(
        random_bytes(32), 'auth.ots.test', 'https://auth.ots.test', 3, (string) $id,
    )],
    // webauthn.create presented at the assertion route.
    ['the wrong ceremony type', fn (PasskeyAuthenticator $a, string $c, int $id): string => $a->assert(
        $c, 'auth.ots.test', 'https://auth.ots.test', 3, (string) $id, type: 'webauthn.create',
    )],
    ['a signature over nothing', fn (PasskeyAuthenticator $a, string $c, int $id): string => $a->assert(
        $c, 'auth.ots.test', 'https://auth.ots.test', 3, (string) $id,
        signatureOverride: random_bytes(70),
    )],
    // A whole registration response posted to the assertion route.
    ['a registration response', fn (PasskeyAuthenticator $a, string $c): string => $a->register(
        $c, 'auth.ots.test', 'https://auth.ots.test',
    )],
    ['nothing that is JSON at all', fn (): string => 'not json'],
    ['an empty body', fn (): string => ''],
]);

it('refuses an assertion for a credential registered to another identity', function (): void {
    [$theirsId, $theirKey] = $this->passkeyEnrolled('theirs');

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');

    // 'mine' has a passkey of its own, so it reaches the screen, and then
    // presents the other account's credential id.
    [$mineId] = $this->passkeyEnrolled('mine');

    $this->post(self::PASSKEY_ORIGIN.'/sign-out');
    $this->passkeySignIn('mine');
    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')->assertOk();

    $this->postJson(self::PASSKEY_ORIGIN.'/sign-in/passkey', [
        'response' => $theirKey->assert(
            $this->passkeyChallenge(),
            self::PASSKEY_HOST,
            self::PASSKEY_ORIGIN,
            signCount: 9,
            userHandle: (string) $theirsId,
        ),
    ])->assertStatus(422);

    expect($this->passkeys($theirsId)[0]->sign_count)->toBe(0)
        ->and($this->passkeys($mineId)[0]->sign_count)->toBe(0)
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeFalse();
});

it('sends somebody with no passkey from the passkey screen to the enrolment screen', function (): void {
    $this->totpIdentity();
    $this->passkeySignIn();

    $this->get(self::PASSKEY_ORIGIN.'/sign-in/passkey')->assertRedirect('/sign-in/totp/enrol');
});
