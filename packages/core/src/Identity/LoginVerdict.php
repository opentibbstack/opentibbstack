<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

/**
 * What one charged attempt was told (Phase 2 deliverable 14, decision 0027,
 * task T18).
 *
 * Three facts and no reason. Decision 0024 section 7's rule for
 * `HandoffAdmission` applied here: "It returns a bool and never a reason. A
 * reason handed to a caller is a reason a template eventually renders." The
 * caller learns whether to carry on, how long to tell the browser to wait, and —
 * for {@see LoginGuard} alone — whether this charge is the one that started or
 * grew a wait, which is the only moment anything is audited.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class LoginVerdict
{
    /**
     * @param  bool  $allowed  Whether the work this attempt asked for may run.
     *                         False means a wait was already in force, nothing
     *                         was charged and nothing changed.
     * @param  int  $retryAfterSeconds  How long is left of the wait, for the
     *                                  `Retry-After` header. Zero when allowed.
     * @param  int  $waitStarted  The wait, in seconds, that **this** charge
     *                            caused. Zero while the charge was still free.
     *                            Non-zero exactly once per step, which is what
     *                            keeps the audit record bounded.
     */
    private function __construct(
        public bool $allowed,
        public int $retryAfterSeconds,
        public int $waitStarted,
    ) {}

    /**
     * Allowed, having been charged.
     */
    public static function allowed(int $waitStarted): self
    {
        return new self(true, 0, $waitStarted);
    }

    /**
     * Refused, because a wait is in force.
     */
    public static function waiting(int $retryAfterSeconds): self
    {
        return new self(false, max(1, $retryAfterSeconds), 0);
    }
}
