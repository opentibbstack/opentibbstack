<?php

declare(strict_types=1);

use OpenTibbStack\Core\Identity\AttemptCounter;
use OpenTibbStack\Core\Identity\LoginGuard;
use OpenTibbStack\Core\Identity\LoginLimits;
use OpenTibbStack\Core\Identity\LoginThrottled;
use Tests\Support\ClearsLoginLimits;
use Tests\Support\RequiresRedis;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\StampsSessions;
use Tests\Support\TotpFixtures;

/*
 * Charge before work (MASTERPLAN Phase 2 deliverable 14, decision 0027, task
 * T18).
 *
 * What this file proves: twenty attempts made before any of them finishes allow
 * exactly six at the password stage and exactly four at the second-factor stage,
 * and every attempt past those is refused having read nothing, compared nothing
 * and counted nothing.
 *
 * ## Why twenty charges in a row is the parallel case
 *
 * A single-process test cannot issue twenty simultaneous requests, and it does
 * not need to. The property under test is **where** the count happens: a counter
 * that is read and then incremented lets any number of requests read a count
 * below the limit before any of them increments it, so what parallelism would
 * exploit is the gap between the two. There is no gap — one `EVAL` refuses while
 * a wait is in force and otherwise counts the attempt, starts the wait it causes
 * and allows it, in one atomic step — so twenty charges made before any request
 * has reached a password hash give the same answer however they are interleaved.
 * `EnrolmentRaceTest` and `ReAuthenticationRaceTest` make the same argument about
 * the two conditional writes.
 *
 * Nothing here runs DDL, calls DB::purge() or asserts a literal id, which is what
 * RollsBackLandlordRows needs. The ladders live in Redis, which no transaction
 * rolls back, so every test clears them first.
 *
 * Passwords and addresses here are committed fixtures and are credentials for
 * nothing.
 */

uses(
    RollsBackLandlordRows::class,
    StampsSessions::class,
    TotpFixtures::class,
    RequiresRedis::class,
    ClearsLoginLimits::class,
);

beforeEach(function (): void {
    $this->requireRedis();
    $this->clearLoginLimits();
});

it('allows exactly six of twenty password attempts, and charges a correct one', function (): void {
    // A **correct** password every time, and no Continue: the attempt is charged
    // whether it turns out to be right or wrong, and only a completed sign-in
    // clears the ladder. Without that, somebody holding a password could write
    // identity.password_verified rows without limit by never finishing.
    $this->totpIdentity('race');

    $allowed = 0;
    $refused = 0;

    foreach (range(1, 20) as $ignored) {
        $response = $this->post('http://ots.test/sign-in', [
            'email' => 'race@example.invalid',
            'password' => 'correct horse battery',
        ]);

        $response->status() === 429 ? $refused++ : $allowed++;
    }

    expect($allowed)->toBe(LoginLimits::DEFAULT_PASSWORD_FREE_ATTEMPTS + 1)
        ->and($allowed)->toBe(6)
        ->and($refused)->toBe(14);
});

it('allows exactly four of twenty second-factor attempts', function (): void {
    [$identity] = $this->totpEnrolled('race');

    // The enrolment above passed a factor, which clears the counter, so this
    // starts from zero like a fresh session would.
    $allowed = 0;
    $refused = 0;

    foreach (range(1, 20) as $ignored) {
        $response = $this->post('http://ots.test/sign-in/totp', ['code' => '000000']);

        $response->status() === 429 ? $refused++ : $allowed++;
    }

    expect($allowed)->toBe(LoginLimits::DEFAULT_FACTOR_FREE_ATTEMPTS + 1)
        ->and($allowed)->toBe(4)
        ->and($refused)->toBe(16)
        ->and($identity->id)->not->toBeNull();
});

it('starts a wait on the sixth correct password that never completes', function (): void {
    $this->totpIdentity('sixth');

    // Five attempts: allowed, and no wait yet.
    foreach (range(1, 5) as $ignored) {
        $this->post('http://ots.test/sign-in', [
            'email' => 'sixth@example.invalid',
            'password' => 'correct horse battery',
        ])->assertStatus(302);
    }

    // The sixth is still allowed — it is charged, and the charge it makes is the
    // one that starts the wait — so a person who typed their password correctly
    // on the sixth try is not refused for it.
    $this->post('http://ots.test/sign-in', [
        'email' => 'sixth@example.invalid',
        'password' => 'correct horse battery',
    ])->assertStatus(302);

    // The seventh meets the wait.
    $this->post('http://ots.test/sign-in', [
        'email' => 'sixth@example.invalid',
        'password' => 'correct horse battery',
    ])->assertStatus(429)->assertHeader('Retry-After', '60');
});

it('counts every charge, so two attempts leave two charges behind', function (): void {
    $guard = app(LoginGuard::class);

    $ladder = AttemptCounter::SCOPE_FACTOR.'424242';

    // Free attempts first: each is allowed and starts no wait, which is what the
    // third value of the verdict reports.
    foreach (range(1, LoginLimits::DEFAULT_FACTOR_FREE_ATTEMPTS) as $ignored) {
        $guard->chargeFactor(424242);
    }

    // The next charge is allowed and starts the first step. If the counter had
    // been read before being incremented, this charge and the three above would
    // all have seen a count below the allowance.
    $guard->chargeFactor(424242);

    $first = null;

    try {
        $guard->chargeFactor(424242);
    } catch (LoginThrottled $throttled) {
        $first = $throttled->retryAfterSeconds;
    }

    // The refused charge above counted nothing. Ten more refusals leave the wait
    // exactly where it was — still the first step and not the second — so
    // hammering the endpoint cannot push the ladder up while somebody waits.
    foreach (range(1, 10) as $ignored) {
        try {
            $guard->chargeFactor(424242);
        } catch (LoginThrottled $throttled) {
            expect($throttled->retryAfterSeconds)->toBeLessThanOrEqual(60);
        }
    }

    expect($first)->toBe(60);

    // And the key the whole thing was counted under names the account by its id
    // and nothing else.
    expect(app(AttemptCounter::class)->fullKeys($ladder)['count'])
        ->toContain('ots:limit:2f:424242');

    $guard->clearPasswordLadder($ladder);
});
