<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Identity\AttemptLadder;

/*
 * The wait one charged attempt starts (Phase 2 deliverable 14, decision 0027,
 * task T18).
 *
 * Pure: no application, no Redis, no clock. What the counter does with these
 * numbers is `tests/Feature/Identity/LoginLimitRaceTest.php`'s.
 */

it('starts no wait while the charge is still free', function (int $charged): void {
    expect(AttemptLadder::waitAfter($charged, 5))->toBe(0);
})->with([
    'the first' => [1],
    'the fourth' => [4],
    'the last free one' => [5],
]);

it('starts the next step on each charge past the allowance', function (int $charged, int $wait): void {
    expect(AttemptLadder::waitAfter($charged, 5))->toBe($wait);
})->with([
    'the sixth starts one minute' => [6, 60],
    'the seventh starts two' => [7, 120],
    'the eighth starts four' => [8, 240],
    'the ninth starts eight' => [9, 480],
    'the tenth starts fifteen' => [10, 900],
]);

it('stays at the top step for ever', function (int $charged): void {
    expect(AttemptLadder::waitAfter($charged, 5))->toBe(900);
})->with([
    'one past the last step' => [11],
    'twenty past it' => [30],
    'a thousand past it' => [1005],
]);

it('moves the whole ladder with the free allowance', function (): void {
    // The second-factor stage ships three free attempts, so its fourth charge is
    // the one that starts a minute — the same ladder, read from a different
    // offset.
    expect(AttemptLadder::waitAfter(3, 3))->toBe(0)
        ->and(AttemptLadder::waitAfter(4, 3))->toBe(60)
        ->and(AttemptLadder::waitAfter(8, 3))->toBe(900);
});

it('keeps the ladder alive for longer than its longest wait', function (): void {
    // A lifetime shorter than the longest step would expire a wait key while the
    // wait it records is still running, and the next attempt would be free.
    // Measured rather than trusted to a comment on the constant.
    expect(AttemptLadder::LIFETIME_SECONDS)->toBeGreaterThanOrEqual(max(AttemptLadder::STEPS));
});

it('never shrinks a wait as the attempts go on', function (): void {
    $previous = 0;

    foreach (range(1, 20) as $charged) {
        $wait = AttemptLadder::waitAfter($charged, 5);

        expect($wait)->toBeGreaterThanOrEqual($previous);

        $previous = $wait;
    }
});
