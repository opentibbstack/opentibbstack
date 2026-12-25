<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Encryption\Totp;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\TotpFactor;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * A code is used once (Phase 2 deliverable 5, decision 0020, task T12).
 *
 * The replay rule is refused by the database and not by PHP: the last accepted
 * step is written with `WHERE last_step IS NULL OR last_step < :step`, and the
 * attempt is accepted only when exactly one row was affected. A SELECT and then
 * an UPDATE would let two concurrent POSTs carrying the same code both pass.
 *
 * `<` and not `!=`, which is the second half: a code from an earlier step cannot
 * be replayed after a later one has been accepted.
 *
 * Time is frozen through the framework clock where the step matters.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class);

it('refuses the same code a second time', function (): void {
    [$identity, $secret] = $this->totpEnrolled();

    $this->post('http://ots.test/sign-out');

    $this->travel(2 * Totp::PERIOD)->seconds();

    $this->totpSignIn();

    $code = $this->totpCode($secret);

    $this->post('http://ots.test/sign-in/totp', ['code' => $code])
        ->assertOk()
        ->assertSee('Second step complete');

    $spent = $this->totpFactor((int) $identity->id)?->last_step;

    // A fresh session, so the refusal cannot be mistaken for "already done".
    $this->post('http://ots.test/sign-out');
    $this->totpSignIn();

    $this->post('http://ots.test/sign-in/totp', ['code' => $code])
        ->assertStatus(422)
        ->assertSee('That code is not correct');

    expect($this->totpFactor((int) $identity->id)?->last_step)->toBe($spent)
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeFalse();
});

it('refuses an earlier step after a later one has been accepted', function (): void {
    [$identity, $secret] = $this->totpEnrolled();

    $this->post('http://ots.test/sign-out');

    $this->travel(2 * Totp::PERIOD)->seconds();

    // The code for the step before now, generated while it is still inside the
    // window.
    $earlier = $this->totpCode($secret, -1);

    $this->totpSignIn();

    // Accept the next step first, which is ahead of the earlier one.
    $this->post('http://ots.test/sign-in/totp', ['code' => $this->totpCode($secret, 1)])
        ->assertOk();

    $spent = $this->totpFactor((int) $identity->id)?->last_step;

    $this->post('http://ots.test/sign-out');
    $this->totpSignIn();

    // The earlier code is still inside the accepted window by time, and is still
    // refused: `last_step < :step` is what refuses it.
    $this->post('http://ots.test/sign-in/totp', ['code' => $earlier])->assertStatus(422);

    expect($spent)->toBe($this->totpStep() + 1)
        ->and($this->totpFactor((int) $identity->id)?->last_step)->toBe($spent);
});

it('refuses a code already spent at enrolment', function (): void {
    [$identity, $secret] = $this->totpEnrolled();

    // Confirming the enrolment spent the step it was confirmed at. Signing in
    // with that same code is a replay, not a fresh attempt.
    $code = $this->totpCode($secret);
    $spent = $this->totpFactor((int) $identity->id)?->last_step;

    $this->post('http://ots.test/sign-out');
    $this->totpSignIn();

    $this->post('http://ots.test/sign-in/totp', ['code' => $code])->assertStatus(422);

    expect($spent)->toBe($this->totpStep())
        ->and($this->totpFactor((int) $identity->id)?->last_step)->toBe($spent);
});

it('refuses the next step a second time, having written that step and not the current one', function (): void {
    [$identity, $secret] = $this->totpEnrolled();

    $this->post('http://ots.test/sign-out');

    $this->travel(2 * Totp::PERIOD)->seconds();

    $this->totpSignIn();

    // The code for the step *after* now. What is written is the step that
    // matched and not the step the clock is on, which is the asymmetry this test
    // exists to pin: accepting t+1 burns t and t-1 along with it.
    $code = $this->totpCode($secret, 1);

    $this->post('http://ots.test/sign-in/totp', ['code' => $code])
        ->assertOk()
        ->assertSee('Second step complete');

    expect($this->totpFactor((int) $identity->id)?->last_step)->toBe($this->totpStep() + 1);

    $this->post('http://ots.test/sign-out');
    $this->totpSignIn();

    // The same code again. `last_step < :step` is false at equality, so the
    // conditional UPDATE affects no row and the attempt is refused.
    $this->post('http://ots.test/sign-in/totp', ['code' => $code])
        ->assertStatus(422)
        ->assertSee('That code is not correct');

    expect($this->totpFactor((int) $identity->id)?->last_step)->toBe($this->totpStep() + 1)
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeFalse();
});

it('leaves the current step spendable once after the previous step was accepted', function (): void {
    [$identity, $secret] = $this->totpEnrolled();

    $this->post('http://ots.test/sign-out');

    $this->travel(2 * Totp::PERIOD)->seconds();

    $this->totpSignIn();

    // Accept the step *before* now, which writes that step and leaves now and
    // the step after it untouched — the other half of the asymmetry above.
    $this->post('http://ots.test/sign-in/totp', ['code' => $this->totpCode($secret, -1)])->assertOk();

    expect($this->totpFactor((int) $identity->id)?->last_step)->toBe($this->totpStep() - 1);

    $this->post('http://ots.test/sign-out');
    $this->totpSignIn();

    $current = $this->totpCode($secret);

    $this->post('http://ots.test/sign-in/totp', ['code' => $current])
        ->assertOk()
        ->assertSee('Second step complete');

    expect($this->totpFactor((int) $identity->id)?->last_step)->toBe($this->totpStep());

    $this->post('http://ots.test/sign-out');
    $this->totpSignIn();

    // And once only.
    $this->post('http://ots.test/sign-in/totp', ['code' => $current])->assertStatus(422);

    expect($this->totpFactor((int) $identity->id)?->last_step)->toBe($this->totpStep())
        ->and(session()->has(PendingSecondFactor::SECOND_FACTOR_KEY))->toBeFalse();
});

it('does not stop a hand-written UPDATE from un-spending a step, and that is the gap', function (): void {
    [$identity, $secret] = $this->totpEnrolled();

    $code = $this->totpCode($secret);

    // The gap, asserted as a gap. `identity_totp` is not a protected table in
    // StatementPolicy, and there is no narrower MySQL grant until decision 0007's
    // second application account arrives in Phase 4, so a writer outside the
    // service can move `last_step` backwards. Nothing in task T12 claims
    // otherwise; this test exists so that the day something closes it, the
    // closure is visible as a failing assertion here rather than discovered.
    DB::connection(LandlordMigrations::CONNECTION)
        ->table(TotpFactor::TABLE)
        ->where('identity_id', $identity->id)
        ->update(['last_step' => null]);

    $this->post('http://ots.test/sign-out');
    $this->totpSignIn();

    // And the spent code works again, which is exactly what the replay rule is
    // for and exactly what a row rewritten outside the application defeats.
    $this->post('http://ots.test/sign-in/totp', ['code' => $code])->assertOk();

    expect($this->totpFactor((int) $identity->id)?->last_step)->toBe($this->totpStep());
});
