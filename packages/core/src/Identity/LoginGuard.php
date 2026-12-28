<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Illuminate\Support\Facades\Log;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Encryption\AddressPseudonym;
use SensitiveParameter;
use Throwable;

/**
 * Whether this attempt may do any work, and the one place a wait is recorded
 * (Phase 2 deliverable 14, decision 0027, task T18).
 *
 * Everything that decides a limit is here: which ladder an attempt is charged
 * against, how many charges are free, and what happens when a charge starts or
 * grows a wait. The services behind the sign-in surfaces ask it one question
 * each and get `void` or a throw.
 *
 * ## Charge before work
 *
 * Every entry point charges before the credential is compared, and throws
 * {@see LoginThrottled} when a wait is in force. A refused attempt therefore
 * reaches no bcrypt comparison, no HMAC over a shared secret, no signature check
 * and no row lock, and is not counted.
 *
 * The one hash a refused attempt still pays is the keyed derivation that keys an
 * address, which is one `hash_hmac` over at most 254 bytes and is the price of
 * treating an address with no account exactly like one with an account. It is
 * microseconds against bcrypt's 150 milliseconds, and it is stated here rather
 * than glossed over.
 *
 * ## Three ladders and three ceilings
 *
 * - The **password** ladder, keyed by the address's pseudonym — or, for a browser
 *   that has completed a sign-in for this account, by that browser's row id
 *   ({@see KnownBrowsers}). Charged by every `POST /sign-in`, whether the password
 *   turns out to be right or wrong, with no refund: a correct password that never
 *   finishes is still an attempt, and without charging it somebody holding a
 *   password could write `identity.password_verified` rows without limit. Only a
 *   **completed sign-in** clears it, and it clears only the ladder that sign-in
 *   actually went through — which is why {@see PendingSecondFactor} remembers
 *   which one on the server.
 * - The **second-factor** ladder, one per account, shared by `POST /sign-in/totp`,
 *   `POST /sign-in/passkey`, `POST /sign-in/recovery`, `POST /re-authenticate` and
 *   `POST /re-authenticate/passkey`. Charged by those five and cleared by a
 *   success on any of them. A correct password clears nothing, which is what
 *   closes the bypass MASTERPLAN records: an expired pending session is otherwise
 *   replaced by signing in again with the same password, and the guesses start
 *   over.
 * - The **enrolment** ladder, with the same free allowance and a key of its own.
 *   Enrolment must never feed the counter above it: somebody enrolling an
 *   authenticator whose phone clock is wrong is not an attacker, and must not be
 *   able to fill the ladder that guards the factors their account already holds.
 * - Three **ceilings**, which are caps on work rather than ladders: the enrolment
 *   page, which creates a row and locks the identity row to do it; the
 *   recovery-code POST, which spends ten bcrypt hashes; and the handoff issue leg,
 *   which mints a row and a hash. A ceiling never grows and never audits.
 *
 * ## What is audited, and why it is bounded
 *
 * One entry when a charge **starts or grows** a wait — never one per attempt —
 * and only when an account exists. An address that holds no account has no
 * `subject_id` to name, nothing a reader of the log could do with an entry, and a
 * dictionary run across a million addresses would otherwise be five million rows
 * in a table that is append-only and never pruned (decision 0016 section 2,
 * AGENTS.md rule 20).
 *
 * The actor stays `system`, for decision 0022 section 3's reason: a refused
 * attempt proves nobody. The IP of the request reaches the entry anyway, encrypted,
 * through `Audit\AuditLog`'s own closure; no caller passes it, and nothing here
 * puts an address, a pseudonym, a cookie value or a count in a column.
 *
 * **A failed audit write does not change the answer.** The wait has already been
 * set by the script that charged the attempt; refusing differently because a row
 * could not be written would hand a reader of the response the difference between
 * an account that exists and one that does not. The failure is reported by class
 * and the person gets the same sentence as everybody else.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class LoginGuard
{
    /**
     * The action a started or grown wait writes.
     *
     * Public because the tests, the audit viewer (Phase 4) and the documentation
     * all name it.
     */
    public const string AUDIT_ACTION_THROTTLED = 'identity.sign_in_throttled';

    /**
     * The audit subject type: the same row `CreateIdentity` writes about.
     */
    public const string AUDIT_SUBJECT = 'identity';

    /**
     * Which ladder the wait was on. One action with three stages rather than
     * three actions, which is decision 0026 section 12's shape for the four
     * causes of a session ending.
     */
    public const string STAGE_PASSWORD = 'password';

    public const string STAGE_SECOND_FACTOR = 'second_factor';

    public const string STAGE_ENROLMENT = 'enrolment';

    public function __construct(
        private WritesAudit $audit,
        private AttemptCounter $counter,
        private LoginLimits $limits,
        private AddressPseudonym $pseudonyms,
    ) {}

    /**
     * The handle one address is keyed by, before anything is read from the
     * database.
     *
     * Null means the address was refused by {@see EmailAddressInput} — blank, bad
     * encoding, whitespace, too long, not an address — and every one of those
     * shares {@see AddressPseudonym::MALFORMED}: there is nothing to derive from,
     * and one fixed handle means a thousand kinds of rubbish queue behind one
     * ladder instead of each getting their own.
     *
     * @param  string|null  $foldedAddress  An address that has already passed and
     *                                      been folded by {@see EmailAddressInput},
     *                                      or null when it was refused.
     *
     * @throws LoginLimitUnavailable when the derivation key is missing or
     *                               malformed, which outside `local` and `testing`
     *                               is unreachable because
     *                               {@see AddressPseudonym::assertConfigured()}
     *                               refused the boot.
     */
    public function pseudonymFor(#[SensitiveParameter] ?string $foldedAddress): string
    {
        if ($foldedAddress === null) {
            return AddressPseudonym::MALFORMED;
        }

        try {
            return $this->pseudonyms->for($foldedAddress);
        } catch (LoginLimitUnavailable $unavailable) {
            // The operator's copy, naming the setting and never the value
            // (AGENTS.md rule 12). Written here rather than inside the
            // derivation, so that `Encryption\AddressPseudonym` stays a function
            // of its inputs with no reporting of its own.
            //
            // A log line and not `report()`: that logs the exception object, and
            // Laravel's formatter writes its stack trace — which here runs through
            // `VerifyCredentials::verify()` and carries the typed address as an
            // argument (AGENTS.md rule 11).
            Log::error(LoginLimitUnavailable::KEY_REPORT);

            throw $unavailable;
        }
    }

    /**
     * Charge one `POST /sign-in`.
     *
     * @param  string  $pseudonym  From {@see pseudonymFor()}.
     * @param  int|null  $identityId  The account the address resolved to, or null
     *                                when it holds none. Used for the audit entry
     *                                and for nothing else: the ladder an unknown
     *                                address is charged against is the same shape
     *                                as a known one's.
     * @param  string|null  $browserRowId  This browser's row id for that account,
     *                                     from {@see KnownBrowsers::ladderHandleFor()},
     *                                     or null when this browser has never
     *                                     completed a sign-in for it.
     * @return string The ladder that was charged, to be remembered on the server
     *                so that a completed sign-in clears this one and no other.
     *
     * @throws LoginThrottled when a wait is in force.
     * @throws LoginLimitUnavailable when Redis could not be reached.
     */
    public function chargePassword(string $pseudonym, ?int $identityId, ?string $browserRowId): string
    {
        $ladder = $browserRowId === null
            ? AttemptCounter::SCOPE_PASSWORD.$pseudonym
            : AttemptCounter::SCOPE_PASSWORD_BROWSER.$browserRowId;

        $this->charged($ladder, $this->limits->passwordFreeAttempts(), self::STAGE_PASSWORD, $identityId);

        return $ladder;
    }

    /**
     * Charge one attempt at a factor the account already holds.
     *
     * @throws LoginThrottled
     * @throws LoginLimitUnavailable
     */
    public function chargeFactor(int $identityId): void
    {
        $this->charged(
            AttemptCounter::SCOPE_FACTOR.$identityId,
            $this->limits->factorFreeAttempts(),
            self::STAGE_SECOND_FACTOR,
            $identityId,
        );
    }

    /**
     * Charge one attempt at confirming a factor being enrolled.
     *
     * @throws LoginThrottled
     * @throws LoginLimitUnavailable
     */
    public function chargeEnrolment(int $identityId): void
    {
        $this->charged(
            AttemptCounter::SCOPE_ENROLMENT.$identityId,
            $this->limits->factorFreeAttempts(),
            self::STAGE_ENROLMENT,
            $identityId,
        );
    }

    /**
     * Count one use against a ceiling, and refuse past it.
     *
     * @param  string  $name  One of {@see AttemptCounter}'s `CEILING_*_NAME`
     *                        constants.
     * @param  int  $ceiling  The matching `CEILING_*` constant.
     *
     * @throws LoginThrottled
     * @throws LoginLimitUnavailable
     */
    public function ceiling(string $name, int $identityId, int $ceiling): void
    {
        $verdict = $this->counter->ceiling($name, $identityId, $ceiling);

        if (! $verdict->allowed) {
            throw LoginThrottled::retryAfter($verdict->retryAfterSeconds);
        }
    }

    /**
     * Forget the password ladder a completed sign-in went through.
     *
     * The ladder is passed in rather than rebuilt, because rebuilding it would
     * need the address, which a session that has finished with the sign-in form no
     * longer holds and must not be made to hold.
     */
    public function clearPasswordLadder(string $ladder): void
    {
        $this->counter->clear($ladder);
    }

    /**
     * Forget this account's second-factor ladder, after a factor has passed.
     */
    public function clearFactor(int $identityId): void
    {
        $this->counter->clear(AttemptCounter::SCOPE_FACTOR.$identityId);
    }

    /**
     * Forget this account's enrolment ladder, after an enrolment is confirmed.
     */
    public function clearEnrolment(int $identityId): void
    {
        $this->counter->clear(AttemptCounter::SCOPE_ENROLMENT.$identityId);
    }

    /**
     * Forget everything an operator's command has just made irrelevant.
     *
     * `ots:set-identity-password` and `ots:reset-identity-factors` both hand an
     * account back to the person who owns it, so a wait left standing would be a
     * new password nobody can use. Called **after** the command's own transaction
     * has committed, because Redis is not in it and a clear that happened inside a
     * rolled-back transaction would be a clear nothing undid.
     *
     * ## Nothing here may throw
     *
     * The password is already set, or the factors are already gone, and the entry
     * saying so is already committed. A method that threw after that point would
     * make the command print a failure for work that succeeded, and the operator
     * would run it again. So:
     *
     *  - the two ladders keyed by the identity id are cleared first, because they
     *    need nothing but the id and are the ones a locked-out person is waiting
     *    on;
     *  - the shared password ladder is keyed by a derivation of the address, so it
     *    is **skipped** — and only it — when `OTS_PSEUDONYM_KEY` is missing or
     *    malformed, with one line naming the setting. The account's shared ladder
     *    then keeps whatever it had until it expires, which is at most a day;
     *  - a Redis that cannot be reached is already swallowed inside
     *    {@see AttemptCounter::clear()}, for the same reason.
     *
     * @param  string|null  $address  The account's address, read from the identity
     *                                row, which holds it plain through Phase 2
     *                                (decision 0017). Null when the row could not
     *                                be read, which skips the shared ladder in the
     *                                same way. It goes no further than the
     *                                derivation.
     * @param  list<string>  $browserRowIds  The rows that have just been deleted,
     *                                       from {@see KnownBrowsers::forget()}.
     */
    public function clearAfterOperatorChange(
        int $identityId,
        #[SensitiveParameter] ?string $address,
        array $browserRowIds,
    ): void {
        $this->counter->clear(AttemptCounter::SCOPE_FACTOR.$identityId);
        $this->counter->clear(AttemptCounter::SCOPE_ENROLMENT.$identityId);

        foreach ($browserRowIds as $rowId) {
            $this->counter->clear(AttemptCounter::SCOPE_PASSWORD_BROWSER.$rowId);
        }

        if ($address === null) {
            return;
        }

        try {
            $pseudonym = $this->pseudonymFor($address);
        } catch (LoginLimitUnavailable) {
            // `pseudonymFor()` has already written the line that names the
            // setting. This one says what was *not* done because of it, so an
            // operator reading the log knows the command still succeeded.
            Log::error(
                'OTS could not clear the shared sign-in wait ladder for an account an operator has just changed, '
                .'because the derivation key is unusable. The account\'s own ladders and its remembered browsers '
                .'were cleared. The shared ladder expires on its own within a day. The command succeeded.',
            );

            return;
        }

        $this->counter->clear(AttemptCounter::SCOPE_PASSWORD.$pseudonym);
    }

    /**
     * Charge one ladder, record a wait that started or grew, or throw.
     *
     * @throws LoginThrottled
     * @throws LoginLimitUnavailable
     */
    private function charged(string $ladder, int $free, string $stage, ?int $identityId): void
    {
        $verdict = $this->counter->charge($ladder, $free);

        if (! $verdict->allowed) {
            throw LoginThrottled::retryAfter($verdict->retryAfterSeconds);
        }

        if ($verdict->waitStarted > 0 && $identityId !== null) {
            $this->recorded($identityId, $stage, $verdict->waitStarted);
        }
    }

    /**
     * Write the one entry a started or grown wait gets.
     *
     * A failure is reported by class and swallowed; see the class docblock for
     * why it may not change the answer.
     */
    private function recorded(int $identityId, string $stage, int $wait): void
    {
        try {
            $this->audit->write(
                action: self::AUDIT_ACTION_THROTTLED,
                subjectType: self::AUDIT_SUBJECT,
                subjectId: (string) $identityId,
                context: ['stage' => $stage, 'wait' => $wait],
            );
        } catch (Throwable $exception) {
            // The class and nothing else, for `pseudonymFor()`'s reason.
            Log::error(sprintf(
                'OTS could not record that a sign-in wait started or grew: [%s]. The wait itself is in force.',
                $exception::class,
            ));
        }
    }
}
