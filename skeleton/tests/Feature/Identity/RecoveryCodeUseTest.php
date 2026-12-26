<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\RecoveryCode;
use OpenTibbStack\Core\Identity\RecoveryCodeFactor;
use OpenTibbStack\Core\Identity\RecoveryCodes;
use OpenTibbStack\Core\Identity\TotpFactor;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * Using a recovery code (Phase 2 deliverable 5, decision 0023 section 2, task
 * T14).
 *
 * What this file proves: a code passes the second factor exactly once, belongs to
 * one account, and is refused for an account that holds no confirmed factor —
 * which is what stops a code standing in for enrolling one.
 *
 * Every refusal here renders the same sentence with the same status; what differs
 * between them is nothing a person at the screen can see.
 *
 * Audit assertions count after $this->landlordAuditBaseline.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, RecoveryFixtures::class);

/**
 * One fresh pending session for an account that already holds codes.
 */
function recoverySignInAgain(string $local = 'totp'): void
{
    test()->post('http://ots.test/sign-out');
    test()->totpSignIn($local);
}

it('passes the second factor and records the method', function (): void {
    [$identity] = $this->totpEnrolled();

    $codes = $this->recoveryCreate();

    recoverySignInAgain();

    $this->post('http://ots.test/sign-in/recovery', ['code' => $codes[0]])
        ->assertOk()
        ->assertSee('Second step complete');

    expect(session()->get(PendingSecondFactor::SECOND_FACTOR_METHOD_KEY))
        ->toBe(RecoveryCodes::SECOND_FACTOR)
        ->and(session()->get(PendingSecondFactor::SECOND_FACTOR_IDENTITY_KEY))->toBe((int) $identity->id)
        // Still nobody signed in: a pass is not a sign-in.
        ->and($this->app->make('auth')->guard()->check())->toBeFalse()
        ->and($this->unusedRecoveryCodes((int) $identity->id))->toBe(RecoveryCode::SET_SIZE - 1);
});

it('refuses the same code twice', function (): void {
    [$identity] = $this->totpEnrolled();

    $codes = $this->recoveryCreate();

    recoverySignInAgain();

    $baseline = (int) AuditEntry::query()->max('id');

    $this->post('http://ots.test/sign-in/recovery', ['code' => $codes[0]])->assertOk();

    $spentAt = DB::connection(LandlordMigrations::CONNECTION)
        ->table(RecoveryCodeFactor::TABLE)
        ->where('identity_id', $identity->id)
        ->where('selector', $this->selectorOf($codes[0]))
        ->value('used_at');

    expect($spentAt)->not->toBeNull();

    recoverySignInAgain();

    $this->post('http://ots.test/sign-in/recovery', ['code' => $codes[0]])->assertStatus(422);

    // The timestamp is untouched by the second attempt, and exactly one spend was
    // audited.
    expect(DB::connection(LandlordMigrations::CONNECTION)
        ->table(RecoveryCodeFactor::TABLE)
        ->where('identity_id', $identity->id)
        ->where('selector', $this->selectorOf($codes[0]))
        ->value('used_at'))->toBe($spentAt)
        ->and(session()->get(PendingSecondFactor::SECOND_FACTOR_METHOD_KEY))->toBeNull();

    $used = AuditEntry::query()
        ->where('id', '>', $baseline)
        ->where('action', RecoveryCodes::AUDIT_ACTION_USED)
        ->count();

    expect($used)->toBe(1);
});

it('refuses a code that belongs to another identity', function (): void {
    $this->totpEnrolled('first');

    $codes = $this->recoveryCreate();

    // A second account, on the same browser, with its own set.
    [$second] = $this->totpEnrolled('second');

    $this->recoveryCreate();

    // Signed in as the **second** account, presenting the first account's code.
    recoverySignInAgain('second');

    $this->post('http://ots.test/sign-in/recovery', ['code' => $codes[0]])->assertStatus(422);

    expect($this->unusedRecoveryCodes((int) $second->id))->toBe(RecoveryCode::SET_SIZE);
});

it('refuses a correct verifier under the wrong selector', function (): void {
    $this->totpEnrolled();

    $codes = $this->recoveryCreate();

    recoverySignInAgain();

    // The verifier of the first code, carried under the second code's selector:
    // the row the selector finds holds a different hash, so it refuses.
    $forged = $this->selectorOf($codes[1]).substr(str_replace(' ', '', $codes[0]), RecoveryCode::SELECTOR_LENGTH);

    $this->post('http://ots.test/sign-in/recovery', ['code' => $forged])->assertStatus(422);

    expect(session()->get(PendingSecondFactor::SECOND_FACTOR_METHOD_KEY))->toBeNull();
});

it('accepts a code however it was typed, and refuses anything that is not one', function (
    string $case,
    string $transform,
    bool $accepted,
): void {
    $this->totpEnrolled();

    $codes = $this->recoveryCreate();

    $raw = str_replace(' ', '', $codes[0]);

    $submitted = match ($transform) {
        'grouped' => $codes[0],
        'unspaced' => $raw,
        'hyphenated' => implode('-', str_split($raw, 4)),
        'lower' => strtolower($codes[0]),
        'short' => substr($raw, 0, 23),
        'long' => $raw.'A',
        'unicode' => substr($raw, 0, 23).'٣',
        'offAlphabet' => substr($raw, 0, 23).'1',
        default => '',
    };

    recoverySignInAgain();

    $this->post('http://ots.test/sign-in/recovery', ['code' => $submitted])
        ->assertStatus($accepted ? 200 : 422);

    expect($case)->toBeString();
})->with([
    ['as it was shown', 'grouped', true],
    ['with the spaces removed', 'unspaced', true],
    ['with hyphens instead of spaces', 'hyphenated', true],
    ['in lower case', 'lower', true],
    ['one character short', 'short', false],
    ['one character long', 'long', false],
    ['with a Unicode digit in it', 'unicode', false],
    ['with a character off the alphabet', 'offAlphabet', false],
    ['empty', 'empty', false],
]);

it('refuses a code for an account that holds no confirmed factor', function (): void {
    // Decision 0023 section 2: a recovery code is a way back into an account that
    // has a second factor, never a substitute for enrolling one. The state is
    // built by hand because the screens cannot reach it — creating codes needs a
    // pass, and a pass needs a factor — and it is exactly the state an operator
    // reset would leave if the codes were not deleted with the factors.
    [$identity] = $this->totpEnrolled();

    $codes = $this->recoveryCreate();

    recoverySignInAgain();

    TotpFactor::query()->where('identity_id', $identity->id)->delete();

    $this->post('http://ots.test/sign-in/recovery', ['code' => $codes[0]])->assertStatus(422);

    expect($this->unusedRecoveryCodes((int) $identity->id))->toBe(RecoveryCode::SET_SIZE)
        ->and(session()->get(PendingSecondFactor::SECOND_FACTOR_METHOD_KEY))->toBeNull();
});

it('writes no audit entry for a refused code', function (): void {
    $this->totpEnrolled();

    $this->recoveryCreate();

    recoverySignInAgain();

    $baseline = (int) AuditEntry::query()->max('id');

    // Deliberate, and the reasoning tasks T9, T12 and T13 each give: an
    // unauthenticated POST appending to an append-only table, with no rate limit
    // until task T18 and no way to prune the table by design, is an unbounded
    // growth path.
    $this->post('http://ots.test/sign-in/recovery', ['code' => 'AAAA AAAA AAAA AAAA AAAA AAAA'])
        ->assertStatus(422);

    expect(AuditEntry::query()->where('id', '>', $baseline)->count())->toBe(0);
});

it('counts a spent code down to the last one', function (): void {
    [$identity] = $this->totpEnrolled();

    $this->recoveryCreate();

    $this->spendAllRecoveryCodesBut((int) $identity->id, 1);

    expect($this->unusedRecoveryCodes((int) $identity->id))->toBe(1);
});

it('can be un-spent by a hand-written UPDATE, which is a recorded gap', function (): void {
    // `identity_recovery_code` is not a protected table in StatementPolicy and
    // there is no narrower MySQL grant until decision 0007's second application
    // account arrives in Phase 4, so a statement that never touches this code can
    // put a spent code back. Asserted as a gap rather than claimed as a
    // guarantee, exactly as TotpReplayTest and PasskeyCounterTest assert theirs.
    [$identity] = $this->totpEnrolled();

    $codes = $this->recoveryCreate();

    recoverySignInAgain();

    $this->post('http://ots.test/sign-in/recovery', ['code' => $codes[0]])->assertOk();

    recoverySignInAgain();

    $this->post('http://ots.test/sign-in/recovery', ['code' => $codes[0]])->assertStatus(422);

    DB::connection(LandlordMigrations::CONNECTION)
        ->table(RecoveryCodeFactor::TABLE)
        ->where('identity_id', $identity->id)
        ->where('selector', $this->selectorOf($codes[0]))
        ->update(['used_at' => null]);

    recoverySignInAgain();

    // The gap: the same code works again.
    $this->post('http://ots.test/sign-in/recovery', ['code' => $codes[0]])->assertOk();
});
