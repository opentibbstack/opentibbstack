<?php

declare(strict_types=1);

use OpenTibbStack\Core\Identity\LoginThrottled;
use Tests\Support\ClearsLoginLimits;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RequiresRedis;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\StampsSessions;
use Tests\Support\TotpFixtures;

/*
 * What a wait says (MASTERPLAN Phase 2 deliverable 14, decision 0027 section 9,
 * task T18).
 *
 * One sentence that says how long to wait, in whole minutes rounded up and in the
 * singular at one, and the same sentence for every kind of address — because the
 * seconds it is built from are the same. `Retry-After` keeps the seconds, which is
 * what the header is defined as.
 *
 * A client that asked for JSON gets the sentence and one flag. The passkey script
 * reads the flag and renders a sentence of **its page's own**, carried on a data
 * attribute: it may never render a response body, and a wait is not a refusal —
 * nothing about the ceremony was wrong, so "that passkey was not accepted" would
 * send somebody to look for a broken key.
 *
 * Nothing here runs DDL, calls DB::purge() or asserts a literal id, which is what
 * RollsBackLandlordRows needs.
 */

uses(
    RollsBackLandlordRows::class,
    StampsSessions::class,
    TotpFixtures::class,
    PasskeyFixtures::class,
    RequiresRedis::class,
    ClearsLoginLimits::class,
);

beforeEach(function (): void {
    $this->requireRedis();
    $this->clearLoginLimits();
    $this->freezeTime();
});

it('rounds the wait up to whole minutes, and writes one minute in the singular', function (
    int $seconds,
    string $expected,
): void {
    expect(LoginThrottled::sentenceFor($seconds))->toBe($expected);
})->with([
    'one second is one minute' => [1, 'Too many attempts. Try again in 1 minute.'],
    'fifty-nine seconds is one minute' => [59, 'Too many attempts. Try again in 1 minute.'],
    'sixty seconds is one minute' => [60, 'Too many attempts. Try again in 1 minute.'],
    'sixty-one seconds is two minutes' => [61, 'Too many attempts. Try again in 2 minutes.'],
    'two minutes' => [120, 'Too many attempts. Try again in 2 minutes.'],
    'the fourth step' => [480, 'Too many attempts. Try again in 8 minutes.'],
    'the top step' => [900, 'Too many attempts. Try again in 15 minutes.'],
    'a second into the top step' => [841, 'Too many attempts. Try again in 15 minutes.'],
]);

it('never says nought minutes', function (): void {
    // Rounded up from at least one second, so the sentence cannot tell somebody to
    // try again in no time at all and then refuse them.
    expect(LoginThrottled::sentenceFor(0))->toBe('Too many attempts. Try again in 1 minute.')
        ->and(LoginThrottled::sentenceFor(-5))->toBe('Too many attempts. Try again in 1 minute.');
});

it('shows the sentence on the page and the seconds in the header', function (): void {
    $this->totpIdentity('sentence');

    foreach (range(1, 6) as $ignored) {
        $this->post('http://ots.test/sign-in', [
            'email' => 'sentence@example.invalid',
            'password' => 'not the password',
        ]);
    }

    $this->post('http://ots.test/sign-in', [
        'email' => 'sentence@example.invalid',
        'password' => 'not the password',
    ])
        ->assertStatus(429)
        ->assertSee('Too many attempts. Try again in 1 minute.')
        // Seconds, not minutes: that is what the header is defined as and what a
        // client reads.
        ->assertHeader('Retry-After', '60');
});

it('says the same thing whatever the address', function (): void {
    $this->totpIdentity('same');

    $answers = [];

    foreach (['same@example.invalid', 'nobody@example.invalid', 'not an address at all'] as $email) {
        foreach (range(1, 6) as $ignored) {
            $this->post('http://ots.test/sign-in', ['email' => $email, 'password' => 'wrong']);
        }

        $response = $this->post('http://ots.test/sign-in', ['email' => $email, 'password' => 'wrong']);

        $answers[] = [$response->status(), $response->getContent(), $response->headers->get('Retry-After')];
    }

    expect($answers[1])->toBe($answers[0])
        ->and($answers[2])->toBe($answers[0])
        ->and($answers[0][0])->toBe(429)
        ->and($answers[0][2])->toBe('60');
});

it('answers JSON with the same sentence and a flag', function (): void {
    $this->enablePasskeys();

    $this->passkeyEnrolled('jsonwait');

    foreach (range(1, 4) as $ignored) {
        $this->post($this::PASSKEY_ORIGIN.'/sign-in/totp', ['code' => '000000']);
    }

    $this->get($this::PASSKEY_ORIGIN.'/sign-in/passkey');

    $this->postJson($this::PASSKEY_ORIGIN.'/sign-in/passkey', ['response' => '{}'])
        ->assertStatus(429)
        ->assertHeader('Retry-After', '60')
        ->assertExactJson([
            'message' => 'Too many attempts. Try again in 1 minute.',
            LoginThrottled::JSON_FLAG => true,
        ]);
});

it('leaves the passkey challenge unspent when a wait refuses the ceremony', function (): void {
    // Charged before the challenge is consumed, so a refused request really does
    // change nothing: the options in the page are still good and the script does
    // not have to make somebody reload for a request the server never read.
    $this->enablePasskeys();

    $this->passkeyEnrolled('unspent');

    foreach (range(1, 4) as $ignored) {
        $this->post($this::PASSKEY_ORIGIN.'/sign-in/totp', ['code' => '000000']);
    }

    $this->get($this::PASSKEY_ORIGIN.'/sign-in/passkey')->assertOk();

    $before = $this->passkeyChallenge();

    expect($before)->not->toBe('');

    $this->postJson($this::PASSKEY_ORIGIN.'/sign-in/passkey', ['response' => '{}'])
        ->assertStatus(429);

    expect($this->passkeyChallenge())->toBe($before);
});

it('carries the wait sentence on every passkey page as a data attribute', function (): void {
    $this->enablePasskeys();

    // The enrolment page, from a pending session with no factor yet.
    $this->totpPendingIdentity('attributes');
    $this->passkeySignIn('attributes');

    $this->get($this::PASSKEY_ORIGIN.'/sign-in/passkey/enrol')
        ->assertOk()
        ->assertSee('data-wait="Too many attempts. Wait a few minutes, then try again."', false);
});

it('carries it on the sign-in and re-authentication pages too', function (): void {
    $this->enablePasskeys();

    [$identityId] = $this->passkeyEnrolled('attributestwo');

    expect($identityId)->toBeGreaterThan(0);

    // The sign-in assertion page.
    $this->get($this::PASSKEY_ORIGIN.'/sign-in/passkey')
        ->assertOk()
        ->assertSee('data-wait="Too many attempts. Wait a few minutes, then try again."', false);

    // And the re-authentication page, which needs a session that is signed in.
    $this->post($this::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post($this::PASSKEY_ORIGIN.'/sign-in/continue');

    $this->get($this::PASSKEY_ORIGIN.'/re-authenticate')
        ->assertOk()
        ->assertSee('data-wait="Too many attempts. Wait a few minutes, then try again."', false);
});
