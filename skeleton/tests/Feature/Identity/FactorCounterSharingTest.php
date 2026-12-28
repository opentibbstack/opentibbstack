<?php

declare(strict_types=1);

use Tests\Support\ClearsLoginLimits;
use Tests\Support\PasskeyAuthenticator;
use Tests\Support\PasskeyFixtures;
use Tests\Support\RequiresRedis;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\StampsSessions;
use Tests\Support\TotpFixtures;

/*
 * One counter covers every surface that checks a factor the account already
 * holds (MASTERPLAN Phase 2 deliverable 14, decision 0027, task T18).
 *
 * MASTERPLAN's task T17 row states the requirement: "T18's limiter must be keyed
 * on the **account**, resolved on the server … so that one counter covers both
 * surfaces and signing out to reach `POST /sign-in/totp` does not buy a second
 * set of guesses."
 *
 * The five surfaces are `POST /sign-in/totp`, `POST /sign-in/passkey`,
 * `POST /sign-in/recovery`, `POST /re-authenticate` and
 * `POST /re-authenticate/passkey`. What this file proves is that they share one
 * key, that a correct password clears none of it, and that **enrolment** feeds
 * none of it — somebody enrolling an authenticator whose phone clock is wrong is
 * not an attacker.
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
});

it('shares one counter between the code screen and the recovery screen', function (): void {
    $this->totpEnrolled('shared');

    // Two charges on the code screen, one on the recovery screen: three, which is
    // the free allowance.
    $this->post('http://ots.test/sign-in/totp', ['code' => '000000'])->assertStatus(422);
    $this->post('http://ots.test/sign-in/totp', ['code' => '000000'])->assertStatus(422);
    $this->post('http://ots.test/sign-in/recovery', ['code' => 'AAAAAAAAAAAAAAAAAAAAAAAA'])->assertStatus(422);

    // The fourth is allowed and starts the wait.
    $this->post('http://ots.test/sign-in/totp', ['code' => '000000'])->assertStatus(422);

    // And the fifth meets it, on **either** screen: the recovery POST is refused
    // by a ladder the code screen filled.
    $this->post('http://ots.test/sign-in/recovery', ['code' => 'AAAAAAAAAAAAAAAAAAAAAAAA'])
        ->assertStatus(429);

    $this->post('http://ots.test/sign-in/totp', ['code' => '000000'])->assertStatus(429);
});

it('shares the same counter with both passkey surfaces', function (): void {
    $this->enablePasskeys();

    [$identityId, $authenticator] = $this->passkeyEnrolled('passkeyshare');

    expect($identityId)->toBeGreaterThan(0)
        ->and($authenticator)->toBeInstanceOf(PasskeyAuthenticator::class);

    // The enrolment above was charged against the **enrolment** ladder, so the
    // shared counter is still empty. Fill it from the code screen.
    $this->post($this::PASSKEY_ORIGIN.'/sign-in/totp', ['code' => '000000']);
    $this->post($this::PASSKEY_ORIGIN.'/sign-in/totp', ['code' => '000000']);
    $this->post($this::PASSKEY_ORIGIN.'/sign-in/totp', ['code' => '000000']);
    $this->post($this::PASSKEY_ORIGIN.'/sign-in/totp', ['code' => '000000']);

    // The sign-in passkey POST meets a wait it never charged.
    $this->get($this::PASSKEY_ORIGIN.'/sign-in/passkey');

    $this->postJson($this::PASSKEY_ORIGIN.'/sign-in/passkey', ['response' => '{}'])
        ->assertStatus(429);
});

it('shares the counter with re-authentication, in both directions', function (): void {
    [, $secret] = $this->totpSignedIn('reauth');

    expect($secret)->not->toBe('');

    // The completed sign-in passed a factor, which cleared the counter. Fill it
    // from inside the signed-in session.
    $this->get('http://ots.test/re-authenticate')->assertOk();

    foreach (range(1, 4) as $ignored) {
        $this->post('http://ots.test/re-authenticate', ['code' => '000000'])->assertStatus(422);
    }

    $this->post('http://ots.test/re-authenticate', ['code' => '000000'])->assertStatus(429);

    // Signing out and starting again does not buy a second set of guesses: the
    // sign-in code screen meets the ladder re-authentication filled. This is the
    // sentence MASTERPLAN's T17 row asks for, asserted.
    $this->post('http://ots.test/sign-out');
    $this->totpSignIn('reauth');

    $this->post('http://ots.test/sign-in/totp', ['code' => '000000'])->assertStatus(429);
});

it('shares the counter with the re-authentication passkey route', function (): void {
    $this->enablePasskeys();

    $this->passkeyEnrolled('reauthpasskey');

    // All the way in, so that the bare `ots.central` routes answer: the enrolment
    // above is the factor pass, and a set of recovery codes is what decision 0023
    // section 4 makes a completed sign-in wait for.
    $this->post($this::PASSKEY_ORIGIN.'/sign-in/recovery-codes');
    $this->post($this::PASSKEY_ORIGIN.'/sign-in/continue');

    // Fill the shared counter from the code route, which this account cannot even
    // use — it holds a passkey and no authenticator — and meet it on the passkey
    // route beside it. One counter, whichever of the two is asked.
    foreach (range(1, 4) as $ignored) {
        $this->post($this::PASSKEY_ORIGIN.'/re-authenticate', ['code' => '000000']);
    }

    $this->postJson($this::PASSKEY_ORIGIN.'/re-authenticate/passkey', ['response' => '{}'])
        ->assertStatus(429);
});

it('does not reset the counter for a correct password', function (): void {
    [, $secret] = $this->totpEnrolled('nopasswordreset');

    expect($secret)->not->toBe('');

    foreach (range(1, 4) as $ignored) {
        $this->post('http://ots.test/sign-in/totp', ['code' => '000000']);
    }

    $this->post('http://ots.test/sign-in/totp', ['code' => '000000'])->assertStatus(429);

    // Signing out and signing in again with the correct password is exactly the
    // bypass MASTERPLAN's T12 row describes — "an expired pending session is
    // replaced by signing in again with the same password" — and it buys nothing:
    // the counter is keyed on the account, not on the session.
    $this->post('http://ots.test/sign-out');
    $this->totpSignIn('nopasswordreset');

    $this->post('http://ots.test/sign-in/totp', ['code' => '000000'])->assertStatus(429);
});

it('clears the counter when a factor really passes', function (): void {
    [, $secret] = $this->totpEnrolled('cleared');

    // Three refused attempts, which is the whole free allowance.
    foreach (range(1, 3) as $ignored) {
        $this->post('http://ots.test/sign-in/totp', ['code' => '000000']);
    }

    // A correct code: allowed, and it clears what the three above charged. The
    // **next** step, because the enrolment this fixture stands on already spent
    // this one and `TotpReplayTest` proves a spent step is refused — a refused
    // replay would clear nothing, which is correct and is not what is under test
    // here.
    // 200 and not a redirect: the authenticator route renders the second-factor
    // page in place, which is the shape task T12 chose.
    $this->post('http://ots.test/sign-in/totp', ['code' => $this->totpCode($secret, 1)])
        ->assertOk();

    // So four more wrong codes are all allowed again rather than meeting a wait
    // after the first. The replay rule refuses the code itself, not the attempt.
    foreach (range(1, 3) as $ignored) {
        $this->post('http://ots.test/sign-in/totp', ['code' => '000000'])->assertStatus(422);
    }
});

it('never lets enrolment feed the counter that guards a real factor', function (): void {
    // A new user with a wrong phone clock confirms an enrolment wrongly several
    // times. That must not fill the ladder in front of the factors the account
    // holds — here there are none yet, which is the point: the two ladders are
    // separate keys and the enrolment one is charged alone.
    $this->totpPendingIdentity('enroller');

    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    foreach (range(1, 3) as $ignored) {
        $this->post('http://ots.test/sign-in/totp/enrol', ['code' => '000000'])->assertStatus(422);
    }

    // The fourth enrolment attempt is allowed and starts the enrolment ladder's
    // own wait.
    $this->post('http://ots.test/sign-in/totp/enrol', ['code' => '000000'])->assertStatus(422);
    $this->post('http://ots.test/sign-in/totp/enrol', ['code' => '000000'])->assertStatus(429);

    // And the shared counter is untouched: the code screen still has its whole
    // allowance.
    foreach (range(1, 3) as $ignored) {
        $this->post('http://ots.test/sign-in/totp', ['code' => '000000'])->assertStatus(422);
    }
});

it('never lets the shared counter stop an enrolment', function (): void {
    // The reverse, which matters just as much: somebody whose account is being
    // guessed at must still be able to finish setting up their authenticator.
    $this->totpPendingIdentity('reverse');

    foreach (range(1, 4) as $ignored) {
        $this->post('http://ots.test/sign-in/totp', ['code' => '000000']);
    }

    $this->post('http://ots.test/sign-in/totp', ['code' => '000000'])->assertStatus(429);

    $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();

    $this->post('http://ots.test/sign-in/totp/enrol', ['code' => '000000'])->assertStatus(422);
});
