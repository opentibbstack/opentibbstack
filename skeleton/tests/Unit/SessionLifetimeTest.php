<?php

declare(strict_types=1);

use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use OpenTibbStack\Core\Identity\SessionLifetime;

/*
 * The three stamps a signed-in session carries (MASTERPLAN Phase 2 deliverable
 * 13, decision 0026 section 1, task T17).
 *
 * A real `Illuminate\Session\Store` over an array handler, and a pinned clock:
 * what a stamp means is a fact about this class, and the gate's behaviour over
 * real requests is proved in `tests/Feature/Identity`.
 */

function t17Store(): Store
{
    $store = new Store('ots-testing-session', new ArraySessionHandler(120));
    $store->start();

    return $store;
}

function t17Lifetime(Store $store, int $now): SessionLifetime
{
    return new SessionLifetime(static fn (): Store => $store, static fn (): int => $now);
}

it('answers null for every stamp a session does not hold', function (): void {
    $lifetime = t17Lifetime(t17Store(), 1_700_000_000);

    expect($lifetime->startedAt())->toBeNull()
        ->and($lifetime->seenAt())->toBeNull()
        ->and($lifetime->version())->toBeNull();
});

it('stamps all three from one clock reading', function (): void {
    $store = t17Store();

    t17Lifetime($store, 1_700_000_000)->stamp(7);

    expect($store->get(SessionLifetime::STARTED_AT_KEY))->toBe(1_700_000_000)
        ->and($store->get(SessionLifetime::SEEN_AT_KEY))->toBe(1_700_000_000)
        ->and($store->get(SessionLifetime::VERSION_KEY))->toBe(7);
});

it('adopts an origin from elsewhere without restarting the clock', function (): void {
    // What a handoff does: the absolute deadline keeps counting from the central
    // sign-in, so entering a practice buys no more of it.
    $store = t17Store();

    t17Lifetime($store, 1_700_003_600)->adopt(1_700_000_000, 4);

    expect($store->get(SessionLifetime::STARTED_AT_KEY))->toBe(1_700_000_000)
        ->and($store->get(SessionLifetime::SEEN_AT_KEY))->toBe(1_700_003_600)
        ->and($store->get(SessionLifetime::VERSION_KEY))->toBe(4);
});

it('moves one key when a request counts as activity', function (): void {
    $store = t17Store();

    t17Lifetime($store, 1_700_000_000)->stamp(2);
    t17Lifetime($store, 1_700_000_900)->touch();

    expect($store->get(SessionLifetime::STARTED_AT_KEY))->toBe(1_700_000_000)
        ->and($store->get(SessionLifetime::SEEN_AT_KEY))->toBe(1_700_000_900)
        ->and($store->get(SessionLifetime::VERSION_KEY))->toBe(2);
});

it('reads a value that is not an integer as nothing', function (): void {
    // A session is client-held state and what it holds is a claim rather than a
    // fact (AGENTS.md rule 17). "Cannot say" is what every caller refuses on.
    $store = t17Store();

    $store->put(SessionLifetime::STARTED_AT_KEY, '1700000000');
    $store->put(SessionLifetime::SEEN_AT_KEY, ['now']);
    $store->put(SessionLifetime::VERSION_KEY, '7');

    $lifetime = t17Lifetime($store, 1_700_000_000);

    expect($lifetime->startedAt())->toBeNull()
        ->and($lifetime->seenAt())->toBeNull()
        ->and($lifetime->version())->toBeNull();
});

it('spells its three keys under one prefix', function (): void {
    // The probe for the architecture sweep that pins `ots.session_` to this one
    // class, and the reason the two configuration keys under the same prefix are
    // excluded there by their exact spelling.
    expect(SessionLifetime::STARTED_AT_KEY)->toBe('ots.session_started_at')
        ->and(SessionLifetime::SEEN_AT_KEY)->toBe('ots.session_seen_at')
        ->and(SessionLifetime::VERSION_KEY)->toBe('ots.session_version');
});
