<?php

declare(strict_types=1);

use OpenTibbStack\Core\Encryption\Totp;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * Checking a code at sign-in (Phase 2 deliverable 5, decision 0020, task T12).
 *
 * What this file proves: an enrolled account is sent to the code screen, the
 * previous, current and next step are accepted, two steps either side are
 * refused, the session is marked and nobody is signed in.
 *
 * The step window is the interoperability decision, not a convenience: one step
 * either side covers ordinary device clock drift (RFC 6238 section 5.2), and a
 * wider window multiplies the guessing surface on an endpoint that is unthrottled
 * until task T18.
 *
 * Time is frozen where the boundary is the point, through the framework clock,
 * which is what the service is handed.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class);

it('sends an enrolled account to the code screen after its password', function (): void {
    [$identity] = $this->totpEnrolled();

    // A fresh browser: the enrolment above is finished, and this is the next
    // sign-in.
    $this->post('http://ots.test/sign-out');

    $this->post('http://ots.test/sign-in', [
        'email' => 'totp@example.invalid',
        'password' => 'correct horse battery',
    ])->assertRedirect('/sign-in/totp');

    $this->get('http://ots.test/sign-in/totp')
        ->assertOk()
        ->assertSee('Enter your code')
        ->assertDontSee('example.invalid')
        ->assertDontSee('practice', escape: false);

    expect($this->app->make('auth')->guard()->check())->toBeFalse()
        ->and(session()->get(PendingSecondFactor::IDENTITY_KEY))->toBe((int) $identity->id);
});

it('accepts the previous, current and next step', function (int $offset): void {
    [$identity, $secret] = $this->totpEnrolled();

    $this->post('http://ots.test/sign-out');

    // Two periods on, deliberately. Confirming the enrolment above **spent** the
    // step it was confirmed at, so a code from that step or earlier is a replay
    // and is refused however correct it is — which is the point of `last_step`
    // and is proved in TotpReplayTest. Moving two steps on puts all three
    // offsets strictly past the spent one, so this test is about the window and
    // not about the replay rule.
    $this->travel(2 * Totp::PERIOD)->seconds();

    $this->totpSignIn();

    $this->post('http://ots.test/sign-in/totp', ['code' => $this->totpCode($secret, $offset)])
        ->assertOk()
        ->assertSee('Second step complete');

    expect($this->totpFactor((int) $identity->id)?->last_step)
        ->toBe($this->totpStep() + $offset)
        ->and(session()->get(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeInt()
        // Still nobody signed in: task T14 is the task that calls the guard.
        ->and($this->app->make('auth')->guard()->check())->toBeFalse();
})->with([
    'the previous step' => [-1],
    'the current step' => [0],
    'the next step' => [1],
]);

it('refuses two steps either side of now', function (int $offset): void {
    [$identity, $secret] = $this->totpEnrolled();

    $before = $this->totpFactor((int) $identity->id)?->last_step;

    $this->post('http://ots.test/sign-out');

    $this->totpSignIn();

    $this->post('http://ots.test/sign-in/totp', ['code' => $this->totpCode($secret, $offset)])
        ->assertStatus(422)
        ->assertSee('That code is not correct');

    expect($this->totpFactor((int) $identity->id)?->last_step)->toBe($before)
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeFalse();
})->with([
    'two steps back' => [-2],
    'two steps forward' => [2],
]);

it('refuses a code that was right at the moment it was generated and is now too old', function (): void {
    [$identity, $secret] = $this->totpEnrolled();

    $this->post('http://ots.test/sign-out');

    // Three periods on first, so the code below is generated well past the step
    // the enrolment spent and is refused for being old rather than for being a
    // replay.
    $this->travel(3 * Totp::PERIOD)->seconds();

    $this->totpSignIn();

    $spent = $this->totpFactor((int) $identity->id)?->last_step;

    $code = $this->totpCode($secret);

    // Two more periods, which puts that code two steps behind. The pending window
    // is ten minutes, so the session itself is still good: what has expired is the
    // code.
    $this->travel(2 * Totp::PERIOD)->seconds();

    $this->post('http://ots.test/sign-in/totp', ['code' => $code])->assertStatus(422);

    expect($this->totpFactor((int) $identity->id)?->last_step)->toBe($spent)
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeFalse();
});

it('refuses a value that is not six ASCII digits, at a refusal and not an error', function (mixed $code): void {
    [$identity, $secret] = $this->totpEnrolled();

    $before = $this->totpFactor((int) $identity->id)?->last_step;

    $this->post('http://ots.test/sign-out');

    $this->totpSignIn();

    // A validation error would be a differently shaped answer that says the input
    // was malformed, which is a second thing to tell somebody holding a stolen
    // session. Every one of these is the same sentence and the same status as a
    // wrong code.
    $this->post('http://ots.test/sign-in/totp', ['code' => $code])
        ->assertStatus(422)
        ->assertSee('That code is not correct');

    expect($this->totpFactor((int) $identity->id)?->last_step)->toBe($before)
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeFalse();
})->with([
    'empty' => [''],
    'five digits' => ['12345'],
    'seven digits' => ['1234567'],
    'letters' => ['abcdef'],
    'a mix' => ['12a456'],
    'a hyphen instead of a space' => ['123-456'],
    'a non-breaking space' => ["123\u{00A0}456"],
    'Arabic-Indic digits' => ['١٢٣٤٥٦'],
    'an array' => [['123456']],
    'nothing at all' => [null],
    'nul bytes' => ["123\0456"],
]);

it('refuses a correct code for somebody else', function (): void {
    [, $mine] = $this->totpEnrolled('mine');
    [$theirs] = $this->totpEnrolled('theirs');

    $theirSecret = $this->totpSecret((int) $theirs->id);

    $this->post('http://ots.test/sign-out');

    // Signed in as 'mine', submitting a code that is correct for 'theirs'. The
    // identity is read from the session on the server and never from input
    // (AGENTS.md rule 17), so this is a wrong code and nothing else.
    $this->totpSignIn('mine');

    $this->post('http://ots.test/sign-in/totp', ['code' => $this->totpCode($theirSecret)])
        ->assertStatus(422);

    expect($mine)->not->toBe($theirSecret)
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeFalse();
});

it('sends somebody with nothing confirmed from the code screen to the enrolment screen', function (): void {
    $this->totpPendingIdentity();

    $this->get('http://ots.test/sign-in/totp')->assertRedirect('/sign-in/totp/enrol');
});
