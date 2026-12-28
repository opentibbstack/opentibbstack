<?php

declare(strict_types=1);

use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use OpenTibbStack\Core\Identity\RecentFactor;
use OpenTibbStack\Core\Identity\RecoveryCodes;
use OpenTibbStack\Core\Identity\VerifyPasskey;
use OpenTibbStack\Core\Identity\VerifyTotp;

/*
 * The pass a sensitive action asks for (MASTERPLAN Phase 2 deliverable 13,
 * decision 0026 section 13, task T17 PR B).
 *
 * A real `Illuminate\Session\Store` over an array handler and a pinned clock, in
 * `SessionLifetimeTest`'s shape: what a pass means is a fact about this class,
 * and the gate's behaviour over real requests is proved in
 * `tests/Feature/Identity`.
 */

function t17bStore(): Store
{
    $store = new Store('ots-testing-session', new ArraySessionHandler(120));
    $store->start();

    return $store;
}

function t17bRecent(Store $store, int $now): RecentFactor
{
    return new RecentFactor(static fn (): Store => $store, static fn (): int => $now);
}

it('holds no pass for a session that has none', function (): void {
    expect(t17bRecent(t17bStore(), 1_700_000_000)->isRecentFor(7))->toBeFalse();
});

it('records three keys and answers for the account it recorded', function (): void {
    $store = t17bStore();

    t17bRecent($store, 1_700_000_900)->record(7, VerifyTotp::SECOND_FACTOR, 1_700_000_000);

    // The time recorded is the one handed in — when the factor was checked — and
    // never the clock reading, which is what makes a Continue press ten minutes
    // later unable to buy a fresh window.
    expect($store->get(RecentFactor::AT_KEY))->toBe(1_700_000_000)
        ->and($store->get(RecentFactor::METHOD_KEY))->toBe(VerifyTotp::SECOND_FACTOR)
        ->and($store->get(RecentFactor::IDENTITY_KEY))->toBe(7)
        ->and(t17bRecent($store, 1_700_000_200)->isRecentFor(7))->toBeTrue();
});

it('is recent at the limit and not one second later', function (int $elapsed, bool $recent): void {
    // Inclusive at the limit, stated as a decision rather than left to whichever
    // comparison was typed.
    $store = t17bStore();

    t17bRecent($store, 1_700_000_000)->record(7, VerifyPasskey::SECOND_FACTOR, 1_700_000_000);

    expect(t17bRecent($store, 1_700_000_000 + $elapsed)->isRecentFor(7))->toBe($recent);
})->with([
    'the same second' => [0, true],
    'just inside' => [RecentFactor::WINDOW_SECONDS - 1, true],
    'exactly at the limit' => [RecentFactor::WINDOW_SECONDS, true],
    'one second past it' => [RecentFactor::WINDOW_SECONDS + 1, false],
]);

it('refuses a pass whose time is in the future', function (): void {
    // A clock that moved backwards, or a session somebody has edited. Neither is
    // a reason to trust a proof, and reading it as "zero seconds old" would make
    // a forged timestamp the longest-lasting pass there is.
    $store = t17bStore();

    t17bRecent($store, 1_700_000_000)->record(7, VerifyTotp::SECOND_FACTOR, 1_700_000_001);

    expect(t17bRecent($store, 1_700_000_000)->isRecentFor(7))->toBeFalse();
});

it('refuses a pass recorded for another account', function (): void {
    $store = t17bStore();

    t17bRecent($store, 1_700_000_000)->record(7, VerifyTotp::SECOND_FACTOR, 1_700_000_000);

    expect(t17bRecent($store, 1_700_000_000)->isRecentFor(8))->toBeFalse();
});

it('records nothing for a recovery code', function (): void {
    // Decision 0026 section 13, through the pair RecoveryCodes already names: a
    // code is a way back in when a factor is not to hand, not a fresh proof of
    // presence.
    $store = t17bStore();

    t17bRecent($store, 1_700_000_000)->record(7, RecoveryCodes::SECOND_FACTOR, 1_700_000_000);

    expect($store->get(RecentFactor::AT_KEY))->toBeNull()
        ->and($store->get(RecentFactor::METHOD_KEY))->toBeNull()
        ->and($store->get(RecentFactor::IDENTITY_KEY))->toBeNull()
        ->and(t17bRecent($store, 1_700_000_000)->isRecentFor(7))->toBeFalse();
});

it('leaves an earlier strong pass alone when a recovery code is recorded', function (): void {
    // The refusal is "write nothing", not "clear the keys": a session that had a
    // real pass does not lose it because something handed this a method it will
    // not record.
    $store = t17bStore();

    $recent = t17bRecent($store, 1_700_000_000);

    $recent->record(7, VerifyTotp::SECOND_FACTOR, 1_700_000_000);
    $recent->record(7, RecoveryCodes::SECOND_FACTOR, 1_700_000_000);

    expect($recent->isRecentFor(7))->toBeTrue()
        ->and($store->get(RecentFactor::METHOD_KEY))->toBe(VerifyTotp::SECOND_FACTOR);
});

it('refuses a pass whose stored method is not one it would have written', function (): void {
    // Fail closed over a session somebody has edited: the method is re-checked on
    // the way out and not only on the way in.
    $store = t17bStore();

    $store->put(RecentFactor::AT_KEY, 1_700_000_000);
    $store->put(RecentFactor::METHOD_KEY, RecoveryCodes::SECOND_FACTOR);
    $store->put(RecentFactor::IDENTITY_KEY, 7);

    expect(t17bRecent($store, 1_700_000_000)->isRecentFor(7))->toBeFalse();
});

it('refuses a pass whose stored values are not integers', function (string $key, mixed $value): void {
    $store = t17bStore();

    t17bRecent($store, 1_700_000_000)->record(7, VerifyTotp::SECOND_FACTOR, 1_700_000_000);
    $store->put($key, $value);

    expect(t17bRecent($store, 1_700_000_000)->isRecentFor(7))->toBeFalse();
})->with([
    'a time that is a string' => [RecentFactor::AT_KEY, '1700000000'],
    'a time that is null' => [RecentFactor::AT_KEY, null],
    'an identity that is a string' => [RecentFactor::IDENTITY_KEY, '7'],
    'a method that is not a string' => [RecentFactor::METHOD_KEY, 7],
]);

it('hands back the challenge it issued, once', function (): void {
    $store = t17bStore();

    $recent = t17bRecent($store, 1_700_000_000);

    $recent->issueChallenge('thirty-two bytes of challenge...', 7);

    expect($recent->takeChallenge(7))->toBe('thirty-two bytes of challenge...')
        // Consumed before verification, so a failed ceremony leaves nothing to
        // grind signatures against.
        ->and($recent->takeChallenge(7))->toBeNull()
        ->and($store->get(RecentFactor::CHALLENGE_KEY))->toBeNull()
        ->and($store->get(RecentFactor::CHALLENGE_AT_KEY))->toBeNull()
        ->and($store->get(RecentFactor::CHALLENGE_IDENTITY_KEY))->toBeNull();
});

it('replaces a challenge on every issue', function (): void {
    // One challenge per session: a second page load invalidates the first, which
    // is what makes a second tab the one that works. A per-tab store would mean a
    // tab identifier from the client deciding which challenge is valid.
    $store = t17bStore();

    $recent = t17bRecent($store, 1_700_000_000);

    $recent->issueChallenge('first challenge', 7);
    $recent->issueChallenge('second challenge', 7);

    expect($recent->takeChallenge(7))->toBe('second challenge');
});

it('forgets a challenge it refuses, whatever the reason', function (
    string $owner,
    int $asker,
    int $elapsed,
): void {
    $store = t17bStore();

    t17bRecent($store, 1_700_000_000)->issueChallenge('a challenge', (int) $owner);

    $taken = t17bRecent($store, 1_700_000_000 + $elapsed)->takeChallenge($asker);

    expect($taken)->toBeNull()
        ->and($store->get(RecentFactor::CHALLENGE_KEY))->toBeNull()
        ->and($store->get(RecentFactor::CHALLENGE_AT_KEY))->toBeNull()
        ->and($store->get(RecentFactor::CHALLENGE_IDENTITY_KEY))->toBeNull();
})->with([
    'issued to another account' => ['7', 8, 0],
    'older than the window' => ['7', 7, RecentFactor::CHALLENGE_SECONDS + 1],
]);

it('refuses a challenge whose time is in the future', function (): void {
    $store = t17bStore();

    $store->put(RecentFactor::CHALLENGE_KEY, base64_encode('a challenge'));
    $store->put(RecentFactor::CHALLENGE_AT_KEY, 1_700_000_001);
    $store->put(RecentFactor::CHALLENGE_IDENTITY_KEY, 7);

    expect(t17bRecent($store, 1_700_000_000)->takeChallenge(7))->toBeNull();
});

it('keeps a challenge good at the limit', function (): void {
    $store = t17bStore();

    t17bRecent($store, 1_700_000_000)->issueChallenge('a challenge', 7);

    expect(t17bRecent($store, 1_700_000_000 + RecentFactor::CHALLENGE_SECONDS)->takeChallenge(7))
        ->toBe('a challenge');
});

it('counts the strong methods, and names them', function (): void {
    // The probe for every assertion above: the pair is the one RecoveryCodes
    // already uses for replacing a set of codes, and `recovery` is not in it.
    expect(RecentFactor::STRONG_METHODS)->toBe([VerifyTotp::SECOND_FACTOR, VerifyPasskey::SECOND_FACTOR])
        ->and(RecentFactor::STRONG_METHODS)->not->toContain(RecoveryCodes::SECOND_FACTOR)
        ->and(RecentFactor::WINDOW_SECONDS)->toBe(300);
});
