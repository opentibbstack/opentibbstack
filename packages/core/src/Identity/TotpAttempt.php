<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder as QueryBuilder;
use OpenTibbStack\Core\Console\LandlordMigrations;
use SensitiveParameter;

/**
 * One attempt at a time-based code, with its cost and its replay rule (Phase 2
 * deliverable 5, decision 0020, task T12; moved here by task T17 PR B).
 *
 * Two things, and nothing else: the **comparison**, which must cost the same
 * whatever the answer, and the **conditional write**, which is what makes a code
 * single use. Everything a code attempt differs about between surfaces — which
 * account it belongs to, which credential version it is checked against, what is
 * audited, and what the session is left holding — stays with the caller.
 *
 * ## Why it is a class of its own
 *
 * Task T17 PR B adds a second surface that checks a code: re-authentication for
 * a sensitive action, against the **signed-in** identity rather than a pending
 * one. A second copy of the three comparisons would be a second place the cost
 * equalisation can drift, and a second copy of the conditional `UPDATE` would be
 * a second reading of what "single use" means. There are now two callers,
 * {@see VerifyTotp} and {@see ReAuthentication}, and one of each.
 *
 * It is a pure move out of {@see VerifyTotp}: the code below is that class's
 * `attempt()`, `matchingStep()`, `usableSecret()`, `digits()` and the `UPDATE`
 * inside `accept()`, unchanged in behaviour and in order.
 *
 * ## Every answer costs exactly three code computations
 *
 * No factor row at all; a row whose enrolment was never confirmed, asked at a
 * sign-in; a row that is already confirmed, asked at an enrolment; a submitted
 * value that is not six ASCII digits; and a wrong code all spend **three**
 * `codeFor()` calls and three `hash_equals()` calls:
 *
 *  - the real secret is used when there is a usable one;
 *  - a fresh dummy secret is used when there is not, and the answer is
 *    discarded.
 *
 * The loop has **no early return**, so a code matching at `t-1` costs what a code
 * matching at `t+1` costs. A submitted value that is not six digits is compared
 * as an empty string: the comparisons still run, and an empty string cannot
 * equal a six-digit code — which a random six-digit placeholder could, about
 * three times in a million.
 *
 * Unlike {@see DummyCredential} the dummy secret is **not** cached and needs no
 * cache: bcrypt is expensive enough that making a hash and comparing a hash are
 * two measurably different costs, and HMAC-SHA1 over eight bytes is not.
 *
 * The one operation a refusal does not pay is {@see advance()}, the conditional
 * `UPDATE`. That is a sub-millisecond difference, and it is written down rather
 * than equalised: equalising it would mean issuing a pointless write on every
 * failed attempt. From task T18 nothing here is reached at all while a wait is in
 * force, so the difference is paid by at most the free attempts an account has.
 *
 * ## Replay is refused by the database
 *
 * The last accepted step is stored, and a new one is written with
 * `WHERE last_step IS NULL OR last_step < :step`. The attempt is accepted only
 * when exactly one row was affected. A `SELECT` and then an `UPDATE` would let
 * two concurrent POSTs carrying the same code both pass; the conditional update
 * makes the database the arbiter and needs no lock. `<` and not `!=`, so a code
 * from an earlier step cannot be replayed after a later one is accepted.
 *
 * It is one column for both surfaces, deliberately: single use is a property of
 * the factor row and not of the screen that asked, so the code that signed
 * somebody in is refused when it is offered again to re-authenticate.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class TotpAttempt
{
    /**
     * How many digits a submitted code must have.
     *
     * Spelt here rather than read from `Encryption\Totp`, so that this class
     * does not reach into the generator for a number it validates input
     * against. `TotpParametersTest` fails if the two ever disagree, through
     * {@see VerifyTotp::CODE_LENGTH}, which is this constant.
     */
    public const int CODE_LENGTH = 6;

    /**
     * How many steps either side of now are accepted.
     *
     * One, which is RFC 6238 section 5.2's recommendation: it covers ordinary
     * device clock drift, and a wider window multiplies the guessing surface for
     * no usability gain (decision 0020 section 3).
     */
    public const int STEP_WINDOW = 1;

    /**
     * The generator arrives as a **factory** rather than as an instance. This is
     * a singleton, and `Tests\Support\CountsTotpOperations` replaces the
     * `GeneratesTotpCodes` binding and forgets the services in front of it: a
     * generator captured at construction would survive that, and the cost test
     * would count nothing while passing.
     *
     * The clock is injected so a test can freeze it. The application binds
     * Carbon's clock, which `travelTo()` moves.
     *
     * @param  Closure(): GeneratesTotpCodes  $codes  The code generator.
     * @param  Closure(): int  $now  The current Unix timestamp.
     */
    public function __construct(
        private DatabaseManager $databaseManager,
        private Closure $codes,
        private Closure $now,
    ) {}

    /**
     * The step whose code equals what was submitted, or null.
     *
     * Null for no row, for the two cross-screen cases {@see usableSecret()}
     * refuses, for a value that is not six ASCII digits, and for a wrong code —
     * and every one of them pays the same three computations.
     *
     * @param  bool  $enrolling  Whether the attempt came from an enrolment
     *                           screen. False for a sign-in and for a
     *                           re-authentication, both of which answer a factor
     *                           the account already holds.
     */
    public function matchedStep(?TotpFactor $factor, #[SensitiveParameter] string $code, bool $enrolling): ?int
    {
        $usable = $this->usableSecret($factor, $enrolling);

        // The three comparisons happen against something on every path. See the
        // class docblock for why the dummy is neither cached nor reused.
        $secret = $usable ?? ($this->codes)()->newSecret();

        $matched = $this->matchingStep($secret, self::digits($code));

        return $usable === null ? null : $matched;
    }

    /**
     * Record this step as spent, refusing a replay.
     *
     * Must be called with a landlord transaction already open, by a caller that
     * has locked the identity row and compared whatever version it checks
     * (decision 0023 section 6).
     *
     * @param  bool  $confirming  Whether this attempt confirms an enrolment, in
     *                            which case `confirmed_at` is written in the same
     *                            statement.
     * @param  int  $now  The timestamp to stamp the row with, read by the caller
     *                    **before** the transaction so that one attempt has one
     *                    time.
     * @return bool True when exactly one row was affected. False means replayed,
     *              or raced by another request that got there first, and the
     *              caller writes nothing.
     */
    public function advance(TotpFactor $factor, int $step, bool $confirming, int $now): bool
    {
        $values = [
            'last_step' => $step,
            'updated_at' => date('Y-m-d H:i:s', $now),
        ];

        if ($confirming) {
            $values['confirmed_at'] = date('Y-m-d H:i:s', $now);
        }

        $affected = $this->landlord()->table(TotpFactor::TABLE)
            ->where('id', $factor->id)
            ->where(static function (QueryBuilder $query) use ($step): void {
                $query->whereNull('last_step')->orWhere('last_step', '<', $step);
            })
            ->update($values);

        return $affected === 1;
    }

    /**
     * The factor row for an identity, or null.
     *
     * Here rather than on each caller because both of them read it the same way,
     * by `identity_id` and with no relation on the published identity model
     * ({@see TotpFactor}'s reason for having none).
     */
    public function factorFor(int $identityId): ?TotpFactor
    {
        $factor = TotpFactor::query()->where('identity_id', $identityId)->first();

        return $factor instanceof TotpFactor ? $factor : null;
    }

    /**
     * The step whose code equals what was submitted, or null.
     *
     * No early return, so every attempt spends the same three computations and
     * the same three comparisons whichever step matches.
     */
    private function matchingStep(#[SensitiveParameter] string $secret, string $digits): ?int
    {
        $codes = ($this->codes)();

        $current = $codes->step(($this->now)());

        $matched = null;

        for ($offset = -self::STEP_WINDOW; $offset <= self::STEP_WINDOW; $offset++) {
            $step = $current + $offset;

            $candidate = $codes->codeFor($secret, $step);

            // `hash_equals` is on the left, so it runs whatever `$matched`
            // already holds: the count of comparisons must not depend on the
            // answer. Constant time over equal-length strings, and `$digits` is
            // either exactly CODE_LENGTH characters or empty.
            if (hash_equals($candidate, $digits) && $matched === null) {
                $matched = $step;
            }
        }

        return $matched;
    }

    /**
     * The secret this attempt may legitimately be checked against, or null.
     *
     * Null for no row; for a row whose enrolment was never confirmed when the
     * attempt came from a sign-in or a re-authentication; and for a row that is
     * **already** confirmed when the attempt came from the enrolment screen. The
     * two cross cases are the ones that would otherwise let one screen do the
     * other's job: a sign-in that accepted an unconfirmed secret would mean
     * enrolment never had to be finished, and an enrolment that re-confirmed a
     * confirmed factor would be a credential change wearing an enrolment's
     * clothes.
     */
    private function usableSecret(?TotpFactor $factor, bool $enrolling): ?string
    {
        if (! $factor instanceof TotpFactor) {
            return null;
        }

        if ($enrolling === $factor->isConfirmed()) {
            // Enrolling a confirmed factor, or answering a code against an
            // unconfirmed one. Both refuse, at the cost of the dummy path.
            return null;
        }

        $secret = $factor->secret;

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    /**
     * The submitted value as exactly six ASCII digits, or an empty string.
     *
     * ASCII spaces are stripped first, because an authenticator app shows a code
     * as `123 456` and a person copies what they see. Nothing else is stripped:
     * a hyphen, a non-breaking space or a Unicode digit is not six ASCII digits
     * and is refused, at the same cost as a wrong code.
     *
     * An empty string rather than a placeholder, so that the comparisons still
     * run and cannot accidentally match (see the class docblock).
     */
    private static function digits(#[SensitiveParameter] string $code): string
    {
        $stripped = str_replace(' ', '', $code);

        if (strlen($stripped) !== self::CODE_LENGTH) {
            return '';
        }

        // strspn over the ASCII digits, not ctype_digit: ctype_digit answers for
        // the locale's idea of a digit and has its own surprises for short
        // strings.
        return strspn($stripped, '0123456789') === self::CODE_LENGTH ? $stripped : '';
    }

    private function landlord(): Connection
    {
        return $this->databaseManager->connection(LandlordMigrations::CONNECTION);
    }
}
