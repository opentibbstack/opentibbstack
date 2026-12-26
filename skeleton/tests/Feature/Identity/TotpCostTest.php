<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Encryption\Totp;
use OpenTibbStack\Core\Identity\TotpFactor;
use OpenTibbStack\Core\Identity\VerifyTotp;
use Tests\Support\CountsTotpOperations;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * Every outcome of an attempt costs the same (Phase 2 deliverable 5, decision
 * 0020, task T12).
 *
 * The promise: no factor enrolled, a factor whose enrolment was never confirmed,
 * a value that is not six digits, a wrong code, and a correct code that has
 * already been used all cost **exactly three** code computations, so that one
 * refusal cannot be told from another by how long the answer took. A dummy
 * secret stands in when there is no usable one, and the loop over the three steps
 * has no early return.
 *
 * No wall-clock assertion anywhere: a timing comparison is flaky, and a flaky
 * test of a security property gets muted. What is asserted is the count of real
 * work, read through a decorator in front of the real generator — the discipline
 * `SignInEnumerationTest` set for bcrypt.
 *
 * The two **cross-screen** cases are here too, because they are the ones that
 * would otherwise be told apart by cost: an unconfirmed factor asked at the code
 * screen, and a confirmed factor asked at the enrolment screen.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, CountsTotpOperations::class);

it('costs three code computations on every refusal at the code screen', function (
    string $case,
    bool $enrol,
    bool $confirm,
    string $code,
): void {
    $identity = $this->totpPendingIdentity();

    if ($enrol) {
        $this->get('http://ots.test/sign-in/totp/enrol')->assertOk();
    }

    $secret = $this->totpSecret((int) $identity->id);

    if ($confirm) {
        $this->post('http://ots.test/sign-in/totp/enrol', ['code' => $this->totpCode($secret)])->assertOk();

        $this->post('http://ots.test/sign-out');
        $this->totpSignIn();
    }

    // The literal `$code` of each case is a template: `spent` means the code this
    // factor has already used, and `wrong` means one two steps out.
    $submitted = match ($code) {
        'spent' => $this->totpCode($secret),
        'wrong' => $this->totpCode($secret, 2),
        default => $code,
    };

    $counter = $this->countTotpOperations();

    $this->post('http://ots.test/sign-in/totp', ['code' => $submitted])->assertStatus(422);

    expect($counter->codes)->toBe(3)
        ->and($case)->toBeString();
})->with([
    // No row at all: the dummy secret is generated and compared against, and the
    // answer is discarded.
    ['no factor enrolled', false, false, '123456'],
    // A row whose enrolment was never confirmed. This is the cross-screen case:
    // the code screen must treat it exactly as no row, or finishing enrolment
    // would be optional.
    ['a factor that was never confirmed', true, false, '123456'],
    ['a factor that was never confirmed, with its own correct code', true, false, 'spent'],
    ['a wrong code against a confirmed factor', true, true, 'wrong'],
    ['a code already spent against a confirmed factor', true, true, 'spent'],
    ['a value that is not six digits', true, true, 'abcdef'],
    ['an empty value', true, true, ''],
]);

it('costs three code computations when a correct code is accepted', function (): void {
    [, $secret] = $this->totpEnrolled();

    $this->post('http://ots.test/sign-out');
    $this->travel(2 * Totp::PERIOD)->seconds();
    $this->totpSignIn();

    $counter = $this->countTotpOperations();

    $this->post('http://ots.test/sign-in/totp', ['code' => $this->totpCode($secret)])->assertOk();

    // The same three. An accepted code additionally pays one conditional UPDATE,
    // which a refusal does not: a sub-millisecond difference on a path that is
    // unthrottled until task T18, written down rather than equalised, because
    // equalising it would mean a pointless write on every failed attempt.
    expect($counter->codes)->toBe(3);
});

it('reads the factor row the same number of times per attempt, whatever the answer', function (bool $enrolled, string $code): void {
    if ($enrolled) {
        [, $secret] = $this->totpEnrolled();

        $this->post('http://ots.test/sign-out');
        $this->totpSignIn();

        $submitted = $code === 'wrong' ? $this->totpCode($secret, 2) : $code;
    } else {
        $this->totpPendingIdentity();

        $submitted = $code === 'wrong' ? '123456' : $code;
    }

    $reads = 0;

    DB::connection(LandlordMigrations::CONNECTION)->listen(
        function (object $query) use (&$reads): void {
            if (is_string($query->sql) && str_contains($query->sql, TotpFactor::TABLE)
                && str_starts_with(strtolower($query->sql), 'select')) {
                $reads++;
            }
        },
    );

    $this->post('http://ots.test/sign-in/totp', ['code' => $submitted])->assertStatus(422);

    // Two SELECTs on every path, and the number is what matters rather than the
    // number two: a refusal that skipped a query would answer faster than one
    // that did not. One is the attempt itself, which reads the row once whether
    // or not there is one to find. The second arrived with task T14: the refused
    // page asks `ChoosesSecondFactor::offersRecovery()` to decide whether to
    // offer the recovery link, and that question starts by asking whether the
    // account holds a confirmed factor. It runs identically on all four paths
    // below — it does not look at the submitted code, at the answer, or at
    // anything else this attempt did — so what the file is about is unchanged.
    //
    // Pinning this at one by reordering that conjunction was considered and
    // rejected: it would have made the count depend on which side of an `&&`
    // somebody wrote first, which is a worse thing for a security property to
    // rest on than a number with a reason beside it.
    expect($reads)->toBe(2);
})->with([
    'no factor, a plausible code' => [false, 'wrong'],
    'no factor, a value that is not a code' => [false, 'abcdef'],
    'a confirmed factor, a wrong code' => [true, 'wrong'],
    'a confirmed factor, a value that is not a code' => [true, 'abcdef'],
]);

it('refuses to re-confirm a confirmed factor at the same cost as a wrong code', function (): void {
    [, $secret] = $this->totpEnrolled();

    $this->travel(2 * Totp::PERIOD)->seconds();

    $counter = $this->countTotpOperations();

    // The other cross-screen case: the enrolment screen must not accept a code
    // for a factor that is already confirmed, and must not answer differently
    // when it refuses.
    $this->post('http://ots.test/sign-in/totp/enrol', ['code' => $this->totpCode($secret)])
        ->assertRedirect('/sign-in/totp');

    expect($counter->codes)->toBe(3);
});

it('spends no code computation on a request that never reaches the service', function (): void {
    // No pending session at all: the middleware refuses before the controller is
    // entered, so there is nothing to compare and nothing to hide. This is the
    // control for the counts above — without it they could pass by counting a
    // path nothing reaches.
    $counter = $this->countTotpOperations();

    $this->post('http://ots.test/sign-in/totp', ['code' => '123456'])->assertRedirect('/sign-in');

    expect($counter->codes)->toBe(0)
        ->and(VerifyTotp::STEP_WINDOW * 2 + 1)->toBe(3);
});
