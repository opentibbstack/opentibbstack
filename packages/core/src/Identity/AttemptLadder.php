<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

/**
 * How long the wait is after a given number of charged attempts (Phase 2
 * deliverable 14, decision 0027, task T18).
 *
 * Max decided the shape on 2026-12-28: a wait that gets longer after repeated
 * failures.
 *
 * ## Charge before work
 *
 * An attempt is **charged** when it is allowed, not when it fails. Checking a
 * counter and then counting the attempt lets any number of parallel requests
 * read a count below the limit before any of them increments it, which is the
 * extra guess this whole mechanism exists to refuse. So one request is one
 * charge, taken before the credential is compared, with no refund: a correct
 * password is charged exactly as a wrong one is, and only a *completed sign-in*
 * clears a password ladder. Without that, somebody holding a password could
 * write `identity.password_verified` rows without limit.
 *
 * A crash between the charge and the comparison leaves the attempt charged. That
 * is the safe direction.
 *
 * ## The numbers
 *
 * With five free attempts, charges 1 to 5 start no wait. Charge 6 is allowed and
 * starts 60 seconds; 7 starts 120; 8 starts 240; 9 starts 480; 10 starts 900; and
 * every charge after that starts 900 again. A request that arrives while a wait
 * is in force is refused and changes nothing — it is not charged, so an attacker
 * hammering the endpoint cannot push the ladder up while the owner waits.
 *
 * ## Why the steps are constants
 *
 * Decision 0026 section 13's reason for the 300-second recent-factor window: the
 * two settings that exist are settings because an operator genuinely needs them
 * ({@see LoginLimits}), and a configurable ladder would need its own range, its
 * own boot refusal and its own rule about how it relates to the ladder's
 * lifetime. Nothing asks for it.
 *
 * Internal (decision 0014 section 3). Pure: no I/O, no clock, no configuration.
 */
final readonly class AttemptLadder
{
    /**
     * The waits, in seconds, in the order they are served.
     *
     * The last entry repeats for ever. Fifteen minutes at the top because beyond
     * that a wait stops being a wait: a ladder is what slows guessing down, and it
     * is deliberately the only thing in this release that does. Nothing here ever
     * stops rising and then stays stopped — every ladder is cleared by the account
     * being used successfully, or by an operator setting a password or resetting
     * the factors.
     *
     * @var list<int>
     */
    public const array STEPS = [60, 120, 240, 480, 900];

    /**
     * How long a ladder and its wait live, in seconds.
     *
     * A whole day, and deliberately not the length of the current wait. A
     * lifetime equal to the wait would let anybody reset the ladder to zero by
     * going quiet for fifteen minutes, which restores full-speed guessing and
     * makes the audit record of a growing wait unbounded — a new ladder writes a
     * new first entry.
     *
     * It must be at least the longest step, or a wait key would expire while the
     * wait it records is still running and the next attempt would be free.
     * `packages/core/tests/Unit/AttemptLadderTest.php` measures that rather than
     * trusting this paragraph.
     */
    public const int LIFETIME_SECONDS = 86400;

    private function __construct() {}

    /**
     * The wait that the given charge number starts, in seconds.
     *
     * Zero while the charge is still free.
     *
     * @param  int  $charged  Which charge this is, counting from 1. The number
     *                        the counter answered *after* incrementing, never a
     *                        number read before it.
     * @param  int  $free  How many charges are free, from {@see LoginLimits}.
     */
    public static function waitAfter(int $charged, int $free): int
    {
        if ($charged <= $free) {
            return 0;
        }

        $step = $charged - $free;

        $steps = self::STEPS;

        return $steps[min($step, count($steps)) - 1];
    }

    /**
     * The steps as the Lua script wants them: one argument per step.
     *
     * @return list<int>
     */
    public static function steps(): array
    {
        return self::STEPS;
    }
}
