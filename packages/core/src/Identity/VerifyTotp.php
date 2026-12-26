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
use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\VerifiesSecondFactor;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\DriverDiagnosis;
use SensitiveParameter;
use Throwable;

/**
 * The time-based second factor of central sign-in (Phase 2 deliverable 5,
 * decisions 0004, 0016 and 0020, task T12).
 *
 * The implementation behind {@see VerifiesSecondFactor}, which is the only part
 * of this an application may name. Everything decided here is decided on the
 * server, once: which account is being enrolled, how long an attempt costs, what
 * is audited, and what the session is left holding.
 *
 * ## Which account, and never from input
 *
 * {@see PendingSecondFactor::activeIdentityId()}, and nothing else. No method
 * here takes an identity, a tenant or an account type: a caller that could name
 * an account could name somebody else's (AGENTS.md rule 17). A stale pending
 * state answers as no pending state does, because the window is applied there.
 *
 * ## Five refusals, one answer, three code computations
 *
 * No factor row at all; a row whose enrolment was never confirmed, asked at the
 * sign-in screen; a submitted value that is not six ASCII digits; a wrong code;
 * and a correct code that has already been used. The caller is told `false` and
 * nothing else.
 *
 * Task T13 added a sixth, before any of them: an account that already holds a
 * **passkey** may not gain an authenticator app from a session that proved only
 * the password ({@see SecondFactorEnrolment}, decision 0021 section 6). That one
 * refuses in {@see beginEnrolment()} rather than in an attempt, because there is
 * no secret to compare against and nothing to equalise the cost of.
 *
 * Every one of them costs **exactly three** `codeFor()` calls and three
 * `hash_equals()` calls:
 *
 *  - the real secret is used when there is a usable one;
 *  - a fresh dummy secret is used when there is not, and the answer is
 *    discarded.
 *
 * The loop over the three steps has **no early return**, so a code matching at
 * `t-1` costs what a code matching at `t+1` costs. A submitted value that is not
 * six digits is compared as an empty string: the comparisons still run, and an
 * empty string cannot equal a six-digit code — which a random six-digit
 * placeholder could, about three times in a million.
 *
 * Unlike {@see DummyCredential} the dummy secret is **not** cached and needs no
 * cache. That class exists because bcrypt is expensive enough that making a hash
 * and comparing a hash are two measurably different costs; HMAC-SHA1 over eight
 * bytes is not, and `random_bytes(20)` is not a hash at all.
 *
 * The one operation a refusal does not pay is the conditional `UPDATE` that an
 * accepted code performs. That is a sub-millisecond difference on a path that is
 * unthrottled until task T18, and it is written down rather than equalised:
 * equalising it would mean issuing a pointless write on every failed attempt,
 * which on an unthrottled endpoint is the worse trade.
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
 * ## A stale pending session is refused (task T14)
 *
 * Decision 0023 section 7. Every step here that shows or stores a factor secret
 * compares {@see CredentialVersion} under a lock on the identity row: showing the
 * secret ({@see secretToShow()}, which also creates the row) and accepting a code
 * ({@see accept()}). A session opened before an operator changed this account's
 * password or reset its factors is refused, which is what makes the operator's
 * change retroactive across the ten-minute window rather than only from the next
 * sign-in. The enrolment rule is re-asked under the same lock when enrolling, so
 * two sessions cannot both store a "first" factor of different kinds.
 *
 * ## What is audited
 *
 * `identity.totp_enrolled` when enrolment is confirmed and
 * `identity.totp_verified` when a code is accepted at sign-in, both inside the
 * same landlord transaction as the write, so neither lands without the other.
 * `writeTolerantly()` is deliberately not used: that allowlist is
 * `ots:migrate-landlord` alone and `TolerantAuditWriteAllowlistTest` fails if a
 * second caller appears.
 *
 * **A refused code writes nothing**, which is a deliberate omission and not an
 * oversight, and the reasoning is task T9's: decision 0007 does not require
 * auditing a refusal, `AGENTS.md` rule 18 lists a login rather than a refused
 * one, and an unauthenticated POST that appends to an append-only table — with no
 * rate limit until task T18 and no way to prune the table by design — is an
 * unbounded growth path. It is worse here than at T9, because guessing a
 * six-digit code is high volume by nature. The failed-attempt record belongs
 * with the rate limit and the lockout counter that make it bounded, which is
 * task T18.
 *
 * No secret, no code and no address reaches an entry, in any column, encrypted
 * or plain: `subject_id` is the identity's row id and `tenant_id` is null,
 * because an identity belongs to the platform and not to a practice. The actor
 * stays `system`, because nobody is signed in — an authenticated actor arrives
 * with task T14, which is the task that authenticates somebody.
 *
 * ## Nobody is signed in
 *
 * No `Auth::login()`. An accepted code marks the session
 * ({@see PendingSecondFactor::markSecondFactorVerified()}) and does nothing
 * else. Task T14 is the only thing that may read that mark as a reason to call
 * the guard.
 *
 * Internal (decision 0014 section 3).
 */
final class VerifyTotp implements VerifiesSecondFactor
{
    /**
     * The audit actions this writes. Public because the tests, the audit viewer
     * (Phase 4) and the documentation all name them.
     */
    public const string AUDIT_ACTION_ENROLLED = 'identity.totp_enrolled';

    public const string AUDIT_ACTION_VERIFIED = 'identity.totp_verified';

    /**
     * An unconfirmed enrolment was thrown away (task T14, decision 0023 section
     * 8).
     *
     * One action with two writers, which is why it lives here rather than on
     * either of them: it is the same fact about the same row reached two ways.
     * `ots:set-identity-password` discards the row because whoever held the old
     * password may have been shown that secret, and {@see VerifyPasskey} discards
     * it when a passkey is stored, because otherwise an abandoned setup could be
     * finished by a password holder after the account had become protected. The
     * two are told apart in the log by `actor_type`: the console actor for the
     * command, `system` for the one written from a pending session (decision 0022
     * section 3).
     */
    public const string AUDIT_ACTION_ENROLMENT_DISCARDED = 'identity.totp_enrolment_discarded';

    /**
     * The audit subject type: the same row `CreateIdentity` writes about.
     */
    public const string AUDIT_SUBJECT = 'identity';

    /**
     * What the context says the second factor was.
     *
     * A fixed slug, so that the day task T13 writes `passkey` the two are told
     * apart in the log rather than inferred from a missing key.
     */
    public const string SECOND_FACTOR = 'totp';

    /**
     * How many digits a submitted code must have.
     *
     * Spelt here rather than read from `Encryption\Totp`, so that this class
     * does not reach into the generator for a number it validates input
     * against. `TotpParametersTest` fails if the two ever disagree.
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
     * The `otpauth://` label's prefix. The id follows it, never an address
     * (decision 0020 section 4).
     */
    public const string LABEL_PREFIX = 'identity:';

    /**
     * @param  Closure(): int  $now  The current Unix timestamp, injected so a
     *                               test can freeze it. The application binds
     *                               Carbon's clock, which `travelTo()` moves.
     * @param  Closure(): string  $issuer  What an authenticator app shows this
     *                                     platform as.
     */
    public function __construct(
        private readonly WritesAudit $audit,
        private readonly DatabaseManager $databaseManager,
        private readonly GeneratesTotpCodes $codes,
        private readonly PendingSecondFactor $pending,
        private readonly SecondFactorEnrolment $enrolment,
        private readonly CredentialVersion $version,
        private readonly Closure $now,
        private readonly Closure $issuer,
    ) {}

    public function isEnrolled(): bool
    {
        $identityId = $this->pending->activeIdentityId();

        if ($identityId === null) {
            return false;
        }

        return $this->factorFor($identityId)?->isConfirmed() === true;
    }

    /**
     * {@inheritDoc}
     *
     * @return array{secret: string, uri: string}|null
     *
     * @throws SignInUnavailable when the row could not be created, in which case
     *                           nothing was stored.
     */
    public function beginEnrolment(): ?array
    {
        $identityId = $this->pending->activeIdentityId();

        if ($identityId === null) {
            return null;
        }

        $secret = $this->secretToShow($identityId);

        if ($secret === null) {
            return null;
        }

        return [
            'secret' => $secret,
            'uri' => $this->codes->provisioningUri(
                $secret,
                self::LABEL_PREFIX.$identityId,
                ($this->issuer)(),
            ),
        ];
    }

    /**
     * The secret this screen may show, under a lock on the identity row, or
     * null.
     *
     * **A whole transaction for a page render**, and that is the point (task T14,
     * decision 0023 section 7). This method does not only *show* a secret: on the
     * first call it **inserts** the factor row. Compared without a lock, a pending
     * session that is stale by an operator reset could win the race and plant a
     * secret it knows — which the real person is then shown on this very screen
     * and adds to their authenticator app. So the row is locked, the credential
     * version is compared under that lock, and only then is the factor row read
     * or created.
     *
     * The enrolment rule is asked here too, for **every** case and not only for a
     * new row (decision 0023 section 8). Task T13 let an unconfirmed row through
     * ungated, reading decision 0021 section 6's "may always be finished"
     * literally; an account that gained a passkey after abandoning a setup could
     * then have that setup finished by somebody holding only the password.
     *
     * @throws SignInUnavailable when the row could not be created, in which case
     *                           nothing was stored.
     */
    private function secretToShow(int $identityId): ?string
    {
        try {
            return $this->landlord()->transaction(function () use ($identityId): ?string {
                // The identity row first, before any factor row: one lock order
                // across the whole identity path (decision 0023 section 6).
                if (! $this->version->matchesPendingLocked($identityId)) {
                    return null;
                }

                if (! $this->enrolment->permits($identityId)) {
                    // The cross-factor gate (decision 0021 section 6). An account
                    // already protected by a passkey may not gain an
                    // authenticator app from a session that only proved the
                    // password.
                    return null;
                }

                $factor = $this->factorFor($identityId);

                if ($factor !== null && $factor->isConfirmed()) {
                    // Re-enrolment is a credential change and is not a Phase 2
                    // operation. The caller sends the person to the code screen.
                    return null;
                }

                $factor ??= $this->create($identityId);

                $secret = $factor->secret;

                // A row this class wrote always has one. An empty value means the
                // row was hand edited, and showing nothing is better than showing
                // a secret nobody's app will accept.
                return is_string($secret) && $secret !== '' ? $secret : null;
            });
        } catch (SignInUnavailable $unavailable) {
            // From create(), which has already reported its diagnosis. The
            // transaction has rolled back, so nothing was stored.
            throw $unavailable;
        } catch (QueryException $exception) {
            report(DriverDiagnosis::of($exception));

            throw SignInUnavailable::auditFailed();
        } catch (Throwable $exception) {
            report($exception);

            throw SignInUnavailable::auditFailed();
        }
    }

    /**
     * {@inheritDoc}
     *
     * @throws SignInUnavailable when the acceptance could not be audited, in
     *                           which case nothing was stored and the step was
     *                           not consumed.
     */
    public function confirmEnrolment(#[SensitiveParameter] string $code): bool
    {
        return $this->attempt($code, enrolling: true);
    }

    /**
     * {@inheritDoc}
     *
     * @throws SignInUnavailable when the acceptance could not be audited, in
     *                           which case nothing was stored and the step was
     *                           not consumed.
     */
    public function verify(#[SensitiveParameter] string $code): bool
    {
        return $this->attempt($code, enrolling: false);
    }

    /**
     * One attempt, at the same cost whatever the answer.
     *
     * @throws SignInUnavailable
     */
    private function attempt(#[SensitiveParameter] string $code, bool $enrolling): bool
    {
        $identityId = $this->pending->activeIdentityId();

        // One SELECT on every path, including when there is no pending session
        // at all. `null` here is the same absence as a missing row.
        $factor = $identityId === null ? null : $this->factorFor($identityId);

        $usable = $this->usableSecret($factor, $enrolling);

        // The three comparisons happen against something on every path. See the
        // class docblock for why the dummy is neither cached nor reused.
        $secret = $usable ?? $this->codes->newSecret();

        $digits = self::digits($code);

        $matched = $this->matchingStep($secret, $digits);

        if ($usable === null || $matched === null || ! $factor instanceof TotpFactor) {
            return false;
        }

        return $this->accept($factor, $matched, $enrolling);
    }

    /**
     * The step whose code equals what was submitted, or null.
     *
     * No early return, so every attempt spends the same three computations and
     * the same three comparisons whichever step matches.
     */
    private function matchingStep(#[SensitiveParameter] string $secret, string $digits): ?int
    {
        $current = $this->codes->step(($this->now)());

        $matched = null;

        for ($offset = -self::STEP_WINDOW; $offset <= self::STEP_WINDOW; $offset++) {
            $step = $current + $offset;

            $candidate = $this->codes->codeFor($secret, $step);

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
     * attempt came from the sign-in screen; and for a row that is **already**
     * confirmed when the attempt came from the enrolment screen. The two cross
     * cases are the ones that would otherwise let one screen do the other's job:
     * a sign-in that accepted an unconfirmed secret would mean enrolment never
     * had to be finished, and an enrolment that re-confirmed a confirmed factor
     * would be a credential change wearing an enrolment's clothes.
     */
    private function usableSecret(?TotpFactor $factor, bool $enrolling): ?string
    {
        if (! $factor instanceof TotpFactor) {
            return null;
        }

        if ($enrolling === $factor->isConfirmed()) {
            // Enrolling a confirmed factor, or signing in against an unconfirmed
            // one. Both refuse, at the cost of the dummy path.
            return null;
        }

        $secret = $factor->secret;

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    /**
     * Write the acceptance, refusing a replay, or refuse the attempt.
     *
     * The conditional `UPDATE` is the replay check: see the class docblock.
     *
     * @throws SignInUnavailable
     */
    private function accept(TotpFactor $factor, int $step, bool $enrolling): bool
    {
        $now = ($this->now)();

        try {
            return $this->landlord()->transaction(function () use ($factor, $step, $enrolling, $now): bool {
                // The identity row first, before the factor row (decision 0023
                // section 6), and the version compared under that lock: a
                // pending session opened before an operator changed this
                // account's credentials may not confirm or answer a factor.
                if (! $this->version->matchesPendingLocked($factor->identity_id)) {
                    return false;
                }

                // Re-asked under the lock when enrolling, so two sessions cannot
                // both store a "first" factor of different kinds (decision 0023
                // section 8). Not asked when signing in: answering a code with a
                // factor the account already holds is not enrolling anything.
                if ($enrolling && ! $this->enrolment->permits($factor->identity_id)) {
                    return false;
                }

                $values = [
                    'last_step' => $step,
                    'updated_at' => date('Y-m-d H:i:s', $now),
                ];

                if ($enrolling) {
                    $values['confirmed_at'] = date('Y-m-d H:i:s', $now);
                }

                $affected = $this->landlord()->table(TotpFactor::TABLE)
                    ->where('id', $factor->id)
                    ->where(static function (QueryBuilder $query) use ($step): void {
                        $query->whereNull('last_step')->orWhere('last_step', '<', $step);
                    })
                    ->update($values);

                if ($affected !== 1) {
                    // Replayed, or raced by another request that got there
                    // first. Nothing was written and nothing is audited.
                    return false;
                }

                $this->audit->write(
                    action: $enrolling ? self::AUDIT_ACTION_ENROLLED : self::AUDIT_ACTION_VERIFIED,
                    subjectType: self::AUDIT_SUBJECT,
                    subjectId: (string) $factor->identity_id,
                    context: ['second_factor' => self::SECOND_FACTOR],
                );

                return true;
            }) && $this->marked();
        } catch (QueryException $exception) {
            // The entry is reported as its codes rather than as itself, for the
            // reason CreateIdentity gives.
            report(DriverDiagnosis::of($exception));

            throw SignInUnavailable::auditFailed();
        } catch (Throwable $exception) {
            report($exception);

            throw SignInUnavailable::auditFailed();
        }
    }

    /**
     * Mark the session and answer true.
     *
     * After the transaction has committed, not inside it: a session write is not
     * part of a database transaction and rolling one back would leave the mark
     * standing for a write that did not happen.
     */
    private function marked(): bool
    {
        $this->pending->markSecondFactorVerified(self::SECOND_FACTOR);

        return true;
    }

    /**
     * Create the pending row for an identity that has none.
     *
     * `forceFill()` in one place, the way `CreateIdentity` fills an identity:
     * the model is totally guarded so that a column a later migration adds is
     * closed by default. `key_ref` is assigned **before** `secret`, because
     * `OpenTibbStack\Core\Casts\EncryptedText` reads the reference out of
     * the attributes it is handed and `forceFill()` assigns in order (decision
     * 0016). It is null, which means the application encrypter's key; Phase 3
     * deliverable 11 is what gives it a value.
     *
     * No audit entry. Showing somebody a secret is not an enrolment — nothing is
     * usable until it is confirmed, and a reload would otherwise append an entry
     * per page view. The audited act is `identity.totp_enrolled`, written when
     * the first correct code confirms it.
     *
     * @throws SignInUnavailable when the row cannot be written.
     */
    private function create(int $identityId): TotpFactor
    {
        $factor = new TotpFactor;

        $factor->forceFill([
            'identity_id' => $identityId,
            'key_ref' => null,
            'secret' => $this->codes->newSecret(),
            'confirmed_at' => null,
            'last_step' => null,
        ]);

        try {
            $factor->save();
        } catch (QueryException $exception) {
            report(DriverDiagnosis::of($exception));

            throw SignInUnavailable::auditFailed();
        }

        return $factor;
    }

    /**
     * The factor row for an identity, or null.
     */
    private function factorFor(int $identityId): ?TotpFactor
    {
        $factor = TotpFactor::query()->where('identity_id', $identityId)->first();

        return $factor instanceof TotpFactor ? $factor : null;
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
