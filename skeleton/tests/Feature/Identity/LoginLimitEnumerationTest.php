<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use OpenTibbStack\Core\Encryption\AddressPseudonym;
use Tests\Support\ClearsLoginLimits;
use Tests\Support\CountsHashOperations;
use Tests\Support\RequiresRedis;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\StampsSessions;
use Tests\Support\TotpFixtures;

/*
 * An address with no account waits exactly as one with an account does
 * (MASTERPLAN Phase 2 deliverable 14, decision 0027, proposal 0007, task T18).
 *
 * `SignInEnumerationTest` proves that five refusals give one answer at one hash.
 * This file proves the same of the **sixth** attempt and everything after it:
 * known, unknown and malformed addresses reach the same status, the same body
 * bytes and the same `Retry-After`, and a request refused during a wait pays no
 * hash at all.
 *
 * That is only possible because every address is keyed the same way. An address
 * in a cache key is AGENTS.md rule 11, and an unkeyed digest of one is the same
 * thing in practice because addresses are guessable, so the handle is a keyed
 * derivation (`Encryption\AddressPseudonym`, proposal 0007). If it were keyed by
 * identity id instead, an unknown address would have no ladder, would never wait,
 * and the difference would be readable from one response.
 *
 * Time is frozen, so `Retry-After` is the same number in all three cases rather
 * than the same number give or take the second the request landed in.
 *
 * Nothing here runs DDL, calls DB::purge() or asserts a literal id, which is what
 * RollsBackLandlordRows needs.
 */

uses(
    RollsBackLandlordRows::class,
    StampsSessions::class,
    TotpFixtures::class,
    RequiresRedis::class,
    ClearsLoginLimits::class,
    CountsHashOperations::class,
);

beforeEach(function (): void {
    $this->requireRedis();
    $this->clearLoginLimits();
    $this->freezeTime();
});

/**
 * Six attempts against one address, and the seventh returned.
 *
 * Six because the sixth is the charge that starts the wait and is still allowed;
 * the seventh is the first one the wait refuses.
 */
function t18Exhaust(mixed $email): TestResponse
{
    foreach (range(1, 6) as $ignored) {
        test()->post('http://ots.test/sign-in', ['email' => $email, 'password' => 'not the password']);
    }

    return test()->post('http://ots.test/sign-in', ['email' => $email, 'password' => 'not the password']);
}

it('answers a known, an unknown and a malformed address identically once a wait is in force', function (): void {
    $this->totpIdentity('known');

    $known = t18Exhaust('known@example.invalid');
    $unknown = t18Exhaust('nobody@example.invalid');
    // `email[]=x` arrives as an array, which `EmailAddressInput` refuses. Every
    // refused address shares one fixed handle, so a thousand kinds of rubbish
    // queue behind one ladder instead of each getting their own.
    $malformed = t18Exhaust(['not', 'a string']);

    expect($known->status())->toBe(429)
        ->and($unknown->status())->toBe($known->status())
        ->and($malformed->status())->toBe($known->status());

    expect($unknown->getContent())->toBe($known->getContent())
        ->and($malformed->getContent())->toBe($known->getContent());

    expect($unknown->headers->get('Retry-After'))->toBe($known->headers->get('Retry-After'))
        ->and($malformed->headers->get('Retry-After'))->toBe($known->headers->get('Retry-After'))
        ->and($known->headers->get('Retry-After'))->toBe('60');
});

it('pays no hash at all for a request refused during a wait', function (): void {
    $this->totpIdentity('nohash');

    t18Exhaust('nohash@example.invalid');

    // Counted after the ladder is full, so what is measured is the refused
    // request alone. A wait that still reached bcrypt would be a wait an attacker
    // could spend the server's CPU through.
    $hasher = $this->countHashOperations();

    $this->post('http://ots.test/sign-in', [
        'email' => 'nohash@example.invalid',
        'password' => 'not the password',
    ])->assertStatus(429);

    expect($hasher->checks)->toBe(0)
        ->and($hasher->makes)->toBe(0);
});

it('pays no hash for an unknown or a malformed address either', function (mixed $email): void {
    t18Exhaust($email);

    $hasher = $this->countHashOperations();

    $this->post('http://ots.test/sign-in', ['email' => $email, 'password' => 'not the password'])
        ->assertStatus(429);

    expect($hasher->checks)->toBe(0);
})->with([
    'an address no account holds' => ['nobody@example.invalid'],
    'a value that is not an address' => [['not', 'a string']],
]);

it('still pays exactly one hash while the attempt is free', function (): void {
    // The promise `SignInEnumerationTest` makes is unchanged by the charge in
    // front of it: a charged attempt that is allowed costs the one comparison it
    // always did, against the real hash or against the dummy.
    $this->totpIdentity('onehash');

    $hasher = $this->countHashOperations();

    $this->post('http://ots.test/sign-in', [
        'email' => 'onehash@example.invalid',
        'password' => 'not the password',
    ])->assertStatus(422);

    $this->post('http://ots.test/sign-in', [
        'email' => 'nobody-at-all@example.invalid',
        'password' => 'not the password',
    ])->assertStatus(422);

    expect($hasher->checks)->toBe(2);
});

it('gives two different addresses two different ladders', function (): void {
    // The derivation has to separate addresses as well as hide them: one shared
    // ladder for every address would mean one stranger's guessing stopping
    // everybody on the platform.
    $this->totpIdentity('first');
    $this->totpIdentity('second');

    t18Exhaust('first@example.invalid');

    $this->post('http://ots.test/sign-in', [
        'email' => 'second@example.invalid',
        'password' => 'not the password',
    ])->assertStatus(422);
});

it('folds two spellings of one address onto one ladder', function (): void {
    // Whatever `EmailAddressInput` folds is what the derivation is handed, so
    // changing the case of an address does not buy a second allowance.
    $this->totpIdentity('folded');

    t18Exhaust('folded@example.invalid');

    $this->post('http://ots.test/sign-in', [
        'email' => 'FOLDED@EXAMPLE.INVALID',
        'password' => 'not the password',
    ])->assertStatus(429);
});

it('derives a handle that is neither the address nor a plain digest of it', function (): void {
    $pseudonym = app(AddressPseudonym::class)->for('folded@example.invalid');

    expect($pseudonym)->not->toContain('folded')
        ->and($pseudonym)->not->toContain('example')
        // Not an unkeyed digest: anybody who could compute one could confirm any
        // address they can guess from a Redis keyspace.
        ->and($pseudonym)->not->toBe(substr(hash('sha256', 'folded@example.invalid'), 0, 32))
        ->and($pseudonym)->toMatch('/\A[0-9a-f]{32}\z/')
        // Stable, or a ladder would not survive the next attempt.
        ->and(app(AddressPseudonym::class)->for('folded@example.invalid'))->toBe($pseudonym);
});
