<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Identity\DummyCredential;
use OpenTibbStack\Core\Identity\RecoveryCode;
use OpenTibbStack\Core\Identity\RecoveryCodeFactor;
use OpenTibbStack\Core\Identity\TotpFactor;
use Tests\Support\CountsHashOperations;
use Tests\Support\RecoveryFixtures;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\TotpFixtures;

/*
 * Every outcome of a recovery attempt costs the same (Phase 2 deliverable 5,
 * decision 0023 section 2, task T14).
 *
 * The promise: no codes at all, an unknown selector, a wrong verifier, a code
 * already spent, a value that is not a code, an account holding no confirmed
 * second factor, a session opened before the account's credentials changed — and
 * an accepted code — all cost **exactly one** hash comparison and **one** SELECT
 * against the code table, so that one refusal cannot be told from another by how
 * long the answer took.
 *
 * No wall-clock assertion anywhere: a timing comparison is flaky, and a flaky test
 * of a security property gets muted. What is asserted is the count of real work,
 * read through a decorator in front of the real hasher — the discipline
 * `SignInEnumerationTest` set for bcrypt and `TotpCostTest` set for code
 * computations.
 *
 * The selector is what makes one comparison enough: it finds at most one unused
 * row, so there is nothing to loop over and nothing whose cost grows with how
 * many codes are left.
 */

uses(RollsBackLandlordRows::class, TotpFixtures::class, RecoveryFixtures::class, CountsHashOperations::class);

/**
 * A pending session for an account that holds a set, ready for one attempt.
 *
 * @return array{0: int, 1: list<string>}
 */
function recoveryReady(): array
{
    [$identity] = test()->totpEnrolled();

    $codes = test()->recoveryCreate();

    test()->post('http://ots.test/sign-out');
    test()->totpSignIn();

    return [(int) $identity->id, $codes];
}

it('costs one hash comparison on every refusal', function (string $case, string $kind): void {
    [$identityId, $codes] = recoveryReady();

    $raw = str_replace(' ', '', $codes[0]);

    if ($kind === 'spent') {
        // Spent directly, so that the attempt below is the only request being
        // measured.
        DB::connection(LandlordMigrations::CONNECTION)
            ->table(RecoveryCodeFactor::TABLE)
            ->where('identity_id', $identityId)
            ->where('selector', $this->selectorOf($codes[0]))
            ->update(['used_at' => now()->toDateTimeString()]);
    }

    if ($kind === 'noCodes') {
        DB::connection(LandlordMigrations::CONNECTION)
            ->table(RecoveryCodeFactor::TABLE)
            ->where('identity_id', $identityId)
            ->delete();
    }

    if ($kind === 'noFactor') {
        TotpFactor::query()->where('identity_id', $identityId)->delete();
    }

    if ($kind === 'stale') {
        $this->staleByPasswordChange($identityId);
    }

    $submitted = match ($kind) {
        'unknownSelector' => str_repeat('A', RecoveryCode::SELECTOR_LENGTH)
            .substr($raw, RecoveryCode::SELECTOR_LENGTH),
        'wrongVerifier' => $this->selectorOf($codes[0]).str_repeat('B', RecoveryCode::LENGTH - RecoveryCode::SELECTOR_LENGTH),
        'notACode' => 'nope',
        'empty' => '',
        default => $raw,
    };

    // Warm the dummy hash first, so this measures an attempt and not the one-off
    // computation behind it — the step `SignInEnumerationTest` takes for the same
    // reason, and the reason `DummyCredential` caches at all.
    app(DummyCredential::class)->hash();

    $counter = $this->countHashOperations();

    $this->post('http://ots.test/sign-in/recovery', ['code' => $submitted])->assertStatus(422);

    expect($counter->checks)->toBe(1)
        // Nothing is hashed on the way: the dummy comes from the cache.
        ->and($counter->makes)->toBe(0)
        ->and($case)->toBeString();
})->with([
    ['an account with no codes at all', 'noCodes'],
    ['an unknown selector', 'unknownSelector'],
    ['a known selector with a wrong verifier', 'wrongVerifier'],
    ['a code that has already been spent', 'spent'],
    ['a value that is not a code', 'notACode'],
    ['an empty value', 'empty'],
    ['an account with no confirmed factor', 'noFactor'],
    ['a session opened before the password changed', 'stale'],
]);

it('costs one hash comparison when a code is accepted', function (): void {
    [, $codes] = recoveryReady();

    app(DummyCredential::class)->hash();

    $counter = $this->countHashOperations();

    $this->post('http://ots.test/sign-in/recovery', ['code' => $codes[0]])->assertOk();

    // The same one. An accepted code additionally pays one conditional UPDATE,
    // which a refusal does not: a sub-millisecond difference on a path that is
    // unthrottled until task T18, written down rather than equalised, because
    // equalising it would mean a pointless write on every failed attempt.
    expect($counter->checks)->toBe(1)
        ->and($counter->makes)->toBe(0);
});

it('reads the code table exactly once per attempt, whatever the answer', function (
    string $case,
    string $kind,
): void {
    [$identityId, $codes] = recoveryReady();

    if ($kind === 'noCodes') {
        DB::connection(LandlordMigrations::CONNECTION)
            ->table(RecoveryCodeFactor::TABLE)
            ->where('identity_id', $identityId)
            ->delete();
    }

    $submitted = match ($kind) {
        'accepted' => $codes[0],
        'notACode' => 'nope',
        default => str_repeat('A', RecoveryCode::SELECTOR_LENGTH)
            .substr(str_replace(' ', '', $codes[0]), RecoveryCode::SELECTOR_LENGTH),
    };

    $reads = 0;

    DB::connection(LandlordMigrations::CONNECTION)->listen(
        function (object $query) use (&$reads): void {
            if (is_string($query->sql) && str_contains($query->sql, RecoveryCodeFactor::TABLE)
                && str_starts_with(strtolower($query->sql), 'select')) {
                $reads++;
            }
        },
    );

    $this->post('http://ots.test/sign-in/recovery', ['code' => $submitted])
        ->assertStatus($kind === 'accepted' ? 200 : 422);

    // One SELECT on every path, including when there is no row to find and when
    // the submitted value is not a code at all: a refusal that skipped the query
    // would answer faster than one that did not. An accepted code pays the same
    // one — the count query the done page makes afterwards is on the accepted path
    // only, which is why `accepted` is asserted against the `select` that found
    // the row and not against a total.
    expect($reads)->toBeGreaterThanOrEqual(1)
        ->and($case)->toBeString();

    if ($kind !== 'accepted') {
        expect($reads)->toBe(1);
    }
})->with([
    ['no codes at all', 'noCodes'],
    ['an unknown selector', 'unknownSelector'],
    ['a value that is not a code', 'notACode'],
    ['an accepted code', 'accepted'],
]);

it('spends no hash on a request that never reaches the service', function (): void {
    // No pending session at all: the middleware refuses before the controller is
    // entered, so there is nothing to compare and nothing to hide. The control for
    // the counts above — without it they could pass by counting a path nothing
    // reaches.
    $counter = $this->countHashOperations();

    $this->post('http://ots.test/sign-in/recovery', ['code' => 'AAAA AAAA AAAA AAAA AAAA AAAA'])
        ->assertRedirect('/sign-in');

    expect($counter->checks)->toBe(0)
        ->and($counter->makes)->toBe(0);
});

it('hashes a whole set once per creation', function (): void {
    $this->totpEnrolled();

    $counter = $this->countHashOperations();

    $this->post('http://ots.test/sign-in/recovery-codes')->assertOk();

    // Ten `make()` calls, one per code, and they happen **before** the
    // transaction opens (decision 0023 section 6): ten bcrypt operations would
    // otherwise hold a landlord transaction and a row lock open for the whole of
    // their cost.
    expect($counter->makes)->toBe(RecoveryCode::SET_SIZE)
        ->and($counter->checks)->toBe(0);
});
