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
 * One sentence that says how long to wait, in **whole minutes rounded up**, with
 * no account state, no practice and no indication of whether an account exists.
 * Rounded up because a person who is told one minute and refused at fifty-nine
 * seconds reads the platform as broken, and in minutes because somebody reading a
 * screen cannot use seconds. "1 minute" is written in the singular.
 *
 * It is the same sentence for every address — one that holds an account, one that
 * holds none, and a value that is not an address — because the seconds it is built
 * from are the same: the ladder a refused address is charged against is the same
 * shape as the ladder a real account is charged against.
 *
 * `Retry-After` carries the **seconds**, because that is what the header is
 * defined as and what a client reads.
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
     * The sentence rendered to the person at the screen, with the wait filled in.
     */
    public const string MESSAGE = 'Too many attempts. Try again in %s.';

    /**
     * How one minute is written. In the singular, because "1 minutes" is the thing
     * people notice about a platform that holds their records.
     */
    public const string ONE_MINUTE = '1 minute';

    /**
     * What a client that asked for JSON is told alongside the sentence.
     *
     * A flag and not a number: the script that reads it renders a sentence of the
     * page's own and never the response body, so what it needs from the answer is
     * which of its own sentences to use.
     */
    public const string JSON_FLAG = 'wait';

    private function __construct(
        /**
         * How long is left of the wait, in whole seconds.
         */
        public readonly int $retryAfterSeconds,
    ) {
        parent::__construct(self::sentenceFor($retryAfterSeconds));
    }

    public static function retryAfter(int $seconds): self
    {
        return new self(max(1, $seconds));
    }

    /**
     * The sentence for a given number of seconds left.
     *
     * Public because the tests and the documentation name it, and because the
     * rounding is the part worth asserting rather than the string.
     */
    public static function sentenceFor(int $seconds): string
    {
        $minutes = (int) ceil(max(1, $seconds) / 60);

        return sprintf(
            self::MESSAGE,
            $minutes === 1 ? self::ONE_MINUTE : $minutes.' minutes',
        );
    }
}
