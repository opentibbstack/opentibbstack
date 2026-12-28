<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use RuntimeException;

/**
 * A wait is in force, so this attempt did nothing (Phase 2 deliverable 14,
 * decision 0027, task T18).
 *
 * Thrown by {@see LoginGuard} before any credential is compared. The request
 * reached no bcrypt comparison, no HMAC over a shared secret, no signature
 * check and no row lock, and it was not charged: a refused request during a wait
 * changes nothing at all.
 *
 * ## One answer for every surface, and why it is 429
 *
 * Every address — one that holds an account, one that holds none, and a value
 * that is not an address at all — is keyed the same way through
 * `Encryption\AddressPseudonym`, so every one of them can reach this exception
 * and the answer tells a stranger nothing it did not already know. That is what
 * makes a status of its own safe here: a 429 reachable only for a real account
 * would be the enumeration oracle the single sign-in refusal sentence exists to
 * close, and a 429 reachable for all three is not.
 *
 * 429 rather than the surface's own 422, because the request was not refused on
 * its content: nothing about it was read. `Retry-After` belongs with it, carries
 * what the browser needs and is identical for all three kinds of address.
 *
 * ## What it may say
 *
 * One sentence, with no number in it, no account state, no practice and no
 * indication of whether an account exists. The seconds are in the header, where
 * a client reads them, and not in prose that somebody screenshots.
 *
 * Internal (decision 0014 section 3) and mapped to a page in
 * `skeleton/bootstrap/app.php`, which is {@see SignInUnavailable}'s shape and
 * for its reason: a core exception that carried an HTTP status would decide the
 * shape of an answer for every surface, including a console command, where there
 * is none.
 */
final class LoginThrottled extends RuntimeException
{
    /**
     * The message rendered to the person at the screen.
     */
    public const string MESSAGE = 'Too many attempts. Try again later.';

    private function __construct(
        /**
         * How long is left of the wait, in whole seconds.
         */
        public readonly int $retryAfterSeconds,
    ) {
        parent::__construct(self::MESSAGE);
    }

    public static function retryAfter(int $seconds): self
    {
        return new self(max(1, $seconds));
    }
}
