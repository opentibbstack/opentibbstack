<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Identity\CreateIdentity;
use OpenTibbStack\Core\Identity\DummyCredential;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Identity\SetIdentityPassword;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\CountsHashOperations;
use Tests\Support\RequiresRedis;
use Tests\Support\RollsBackLandlordRows;
use Tests\TestCase;

/*
 * No account enumeration (Phase 2 deliverable 3, task T9).
 *
 * Five things refuse a sign-in: an address no account holds, a wrong password,
 * an account whose password is still null, a stored value that is not a bcrypt
 * hash at all, and an account type that may not sign in. Task T15 adds a sixth,
 * suspension.
 *
 * Every one of them must be indistinguishable from the others in the response
 * **and** in the time it took, or the platform tells a stranger which addresses
 * hold accounts — which for a specialist practice is close to a patient list.
 *
 * Two things are therefore proved here:
 *
 *  - the response bodies are identical, byte for byte, once the CSRF token is
 *    masked (the token is the one thing that legitimately differs);
 *  - the sign-in costs exactly one hash comparison per attempt, whatever the
 *    cause, and the dummy hash is read from the cache rather than computed on
 *    every refusal.
 *
 * **No timing assertion is made.** A wall-clock comparison on a developer
 * machine or in CI is flaky, and a flaky test of a security property is worse
 * than none: it gets muted. What is asserted is the thing timing depends on,
 * which is the number of bcrypt operations.
 *
 * **No refused attempt is audited**, and that is asserted here too. Decision 0007
 * does not require it and AGENTS.md rule 18 lists a login rather than a refused
 * one, while an unauthenticated POST that appends to an append-only table with no
 * rate limit is an unbounded growth path. The failed-attempt record belongs with
 * the rate limit and the lockout counter, which is task T18.
 */

uses(RollsBackLandlordRows::class, CountsHashOperations::class, RequiresRedis::class);

/**
 * The response body with the CSRF token masked, which is what "byte-identical"
 * means for a page carrying a form.
 */
function t9Masked(string $body): string
{
    return (string) preg_replace('/name="_token" value="[^"]+"/', 'name="_token" value="TOKEN"', $body);
}

/**
 * One attempt, and the masked body it answered with.
 *
 * @param  array<string, mixed>  $credentials
 */
function t9Attempt(array $credentials): string
{
    /** @var TestCase $case */
    $case = test();

    $response = $case->post('http://ots.test/sign-in', $credentials);

    $response->assertStatus(422);

    return t9Masked($response->getContent() === false ? '' : (string) $response->getContent());
}

beforeEach(function (): void {
    $this->requireRedis();

    // A known account with a password, one with none, one whose stored value is
    // not a hash at all, and one of a type that may not sign in.
    $withPassword = app(CreateIdentity::class)->create('known@example.invalid', AccountType::PracticeUser);
    app(SetIdentityPassword::class)->set((int) $withPassword->id, 'correct horse battery');

    app(CreateIdentity::class)->create('nopassword@example.invalid', AccountType::PracticeUser);

    $corrupt = app(CreateIdentity::class)->create('corrupt@example.invalid', AccountType::PracticeUser);

    // Straight onto the column, which is how this really happens: a hand edit, a
    // restored backup, or a writer that did not go through the hasher. The
    // column is plain and has no check constraint.
    DB::connection(LandlordMigrations::CONNECTION)
        ->table(Identity::TABLE)
        ->where('id', $corrupt->id)
        ->update(['password' => 'not-a-hash']);

    app(CreateIdentity::class)->create('patient@example.invalid', AccountType::Patient);
});

it('answers every refusal with the same bytes', function (): void {
    $bodies = [
        'unknown address' => t9Attempt([
            'email' => 'nobody@example.invalid',
            'password' => 'correct horse battery',
        ]),
        'wrong password' => t9Attempt([
            'email' => 'known@example.invalid',
            'password' => 'the wrong passphrase',
        ]),
        'no password set' => t9Attempt([
            'email' => 'nopassword@example.invalid',
            'password' => 'correct horse battery',
        ]),
        'stored value is not a hash' => t9Attempt([
            'email' => 'corrupt@example.invalid',
            'password' => 'not-a-hash',
        ]),
        'account type may not sign in' => t9Attempt([
            'email' => 'patient@example.invalid',
            'password' => 'correct horse battery',
        ]),
    ];

    expect(array_unique(array_values($bodies)))->toHaveCount(1)
        ->and($bodies['unknown address'])->toContain('Those sign-in details are not correct.');

    // Nothing in the page says which of the five it was. The words "password"
    // and "email address" are in the form's own labels, so what is asserted is
    // the absence of a cause rather than the absence of a noun.
    foreach (['no such', 'does not exist', 'no account', 'incorrect password', 'suspended', 'patient'] as $tell) {
        expect($bodies['unknown address'])->not->toContain($tell);
    }
});

it('costs exactly one hash comparison, whatever the cause', function (
    string $email,
    string $password,
): void {
    // Warm the dummy hash first, so this measures an attempt and not the one-off
    // computation behind it.
    app(DummyCredential::class)->hash();

    $counter = $this->countHashOperations();

    t9Attempt(['email' => $email, 'password' => $password]);

    expect($counter->checks)->toBe(1)
        // Nothing is hashed on the way: the dummy comes from the cache.
        ->and($counter->makes)->toBe(0);
})->with([
    'unknown address' => ['nobody@example.invalid', 'correct horse battery'],
    'wrong password' => ['known@example.invalid', 'the wrong passphrase'],
    'no password set' => ['nopassword@example.invalid', 'correct horse battery'],
    'stored value is not a hash' => ['corrupt@example.invalid', 'not-a-hash'],
    'account type may not sign in' => ['patient@example.invalid', 'correct horse battery'],
    'an address that is not an address' => ['not an address', 'correct horse battery'],
    'an empty address' => ['', ''],
]);

it('costs one comparison for a correct password too', function (): void {
    app(DummyCredential::class)->hash();

    $counter = $this->countHashOperations();

    $this->post('http://ots.test/sign-in', [
        'email' => 'known@example.invalid',
        'password' => 'correct horse battery',
    ])->assertRedirect('/sign-in/totp/enrol');

    expect($counter->checks)->toBe(1)
        ->and($counter->makes)->toBe(0);
});

it('computes the dummy hash once and keeps it in the cache', function (): void {
    Cache::forget(app(DummyCredential::class)->cacheKey());

    $counter = $this->countHashOperations();

    // The cold path: one make for the dummy, one check for the attempt.
    t9Attempt(['email' => 'nobody@example.invalid', 'password' => 'correct horse battery']);

    expect($counter->makes)->toBe(1)
        ->and($counter->checks)->toBe(1)
        ->and(Cache::has(app(DummyCredential::class)->cacheKey()))->toBeTrue();

    // The warm path, in the same process: no second computation.
    t9Attempt(['email' => 'nobody@example.invalid', 'password' => 'correct horse battery']);

    expect($counter->makes)->toBe(1)
        ->and($counter->checks)->toBe(2);
});

it('keys the dummy hash by the hashing driver and cost', function (): void {
    // A dummy hash made at a different cost takes a different time to compare,
    // which would put the timing difference back on the day somebody raises
    // BCRYPT_ROUNDS.
    expect(app(DummyCredential::class)->cacheKey())
        ->toBe(DummyCredential::CACHE_KEY.':bcrypt:'.config('hashing.bcrypt.rounds'));
});

it('falls back to computing a dummy hash when the cached value is not one', function (): void {
    // Shared state: a cache entry can hold anything. A value that is not a hash
    // must not reach check(), which would throw rather than answer.
    Cache::forever(app(DummyCredential::class)->cacheKey(), 'not-a-hash');

    $counter = $this->countHashOperations();

    t9Attempt(['email' => 'nobody@example.invalid', 'password' => 'correct horse battery']);

    expect($counter->makes)->toBe(1)
        ->and($counter->checks)->toBe(1);
});

it('audits no refused attempt, of any cause', function (): void {
    $baseline = (int) DB::connection(LandlordMigrations::CONNECTION)
        ->table(AuditEntry::TABLE)
        ->max('id');

    t9Attempt(['email' => 'nobody@example.invalid', 'password' => 'correct horse battery']);
    t9Attempt(['email' => 'known@example.invalid', 'password' => 'the wrong passphrase']);
    t9Attempt(['email' => 'nopassword@example.invalid', 'password' => 'correct horse battery']);
    t9Attempt(['email' => 'corrupt@example.invalid', 'password' => 'not-a-hash']);
    t9Attempt(['email' => 'patient@example.invalid', 'password' => 'correct horse battery']);

    expect(AuditEntry::query()->where('id', '>', $baseline)->count())->toBe(0)
        // And nothing was left in the session either.
        ->and(session()->has(PendingSecondFactor::IDENTITY_KEY))->toBeFalse();
});
