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
 * The comparison itself, its cost equalisation and the conditional `UPDATE` that
 * makes a code single use moved to {@see TotpAttempt} in task T17 PR B, when
 * re-authentication became a second surface that checks a code against a
 * **signed-in** identity. Nothing about them changed; see that class for the
 * three computations, the dummy secret and the replay rule. What stays here is
 * everything a code attempt differs about between the two surfaces: which
 * account it belongs to, which credential version it is checked against, what is
 * audited, and what the session is left holding.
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
 * one, and a POST that appends to an append-only table with no way to prune it is
 * an unbounded growth path. It is worse here than at T9, because guessing a
 * six-digit code is high volume by nature. Task T18 wrote the bounded record it
 * owed, and it is deliberately not one per attempt: one entry when a wait starts
 * or grows ({@see LoginGuard}), and none at all for an address that holds no
 * account.
 *
 * No secret, no code and no address reaches an entry, in any column, encrypted
 * or plain: `subject_id` is the identity's row id and `tenant_id` is null,
 * because an identity belongs to the platform and not to a practice. The actor
 * stays `system`, because nobody is signed in — an authenticated actor arrives
 * with task T14, which is the task that authenticates somebody.
 *
 * ## The QR image (task T12a)
 *
 * {@see beginEnrolment()} returns a third value, `qr`, which is the provisioning
 * URI as a module matrix turned into SVG path data by {@see EnrolmentQrCode} —
 * data rather than markup, built after the transaction has committed, and null
 * whenever it cannot be made. It is a credential on the same terms as the
 * secret.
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
     * The number {@see TotpAttempt} validates input against, re-exported here
     * because the tests, `TotpParametersTest` and the documentation all name it
     * on this class. One value, two spellings, and the first cannot drift from
     * the second.
     */
    public const int CODE_LENGTH = TotpAttempt::CODE_LENGTH;

    /**
     * How many steps either side of now are accepted.
     *
     * One, which is RFC 6238 section 5.2's recommendation: it covers ordinary
     * device clock drift, and a wider window multiplies the guessing surface for
     * no usability gain (decision 0020 section 3). Re-exported from
     * {@see TotpAttempt} for {@see CODE_LENGTH}'s reason.
     */
    public const int STEP_WINDOW = TotpAttempt::STEP_WINDOW;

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
        private readonly EnrolmentQrCode $qrCode,
        private readonly TotpAttempt $attempts,
        private readonly PendingSecondFactor $pending,
        private readonly SecondFactorEnrolment $enrolment,
        private readonly CredentialVersion $version,
        private readonly LoginGuard $guard,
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
     * The URI is built, and the QR image drawn from it, **after** the
     * transaction {@see secretToShow()} holds has committed. Neither reads or
     * writes anything: encoding a few hundred modules is pure computation that
     * must not sit inside a transaction holding a lock on an identity row, where
     * it would widen the window every other request on that account waits
     * through (task T12a).
     *
     * @return array{secret: string, uri: string, qr: array{size: int, path: string}|null}|null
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

        // A ceiling and not a ladder (task T18, decision 0027): this page creates
        // the unconfirmed factor row on its first call and locks the identity row
        // to do it, so it is a cost rather than a guess. Thirty openings in ten
        // minutes is somebody reloading a page they are confused by. Counted
        // before the transaction opens, so a refused request never takes the lock.
        $this->guard->ceiling(
            AttemptCounter::CEILING_ENROLMENT_PAGE_NAME,
            $identityId,
            AttemptCounter::CEILING_ENROLMENT_PAGE,
        );

        $secret = $this->secretToShow($identityId);

        if ($secret === null) {
            return null;
        }

        $uri = $this->codes->provisioningUri(
            $secret,
            self::LABEL_PREFIX.$identityId,
            ($this->issuer)(),
        );

        return [
            'secret' => $secret,
            'uri' => $uri,
            // Null when the image cannot be made, which the screen renders as
            // the key and the URI alone. It never throws; see EnrolmentQrCode.
            'qr' => $this->qrCode->forUri($uri),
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

        if ($identityId !== null) {
            // Charged before the three cost-equalised computations and the
            // conditional `UPDATE` (task T18, decision 0027), so a refused attempt
            // computes no HMAC and takes no lock.
            //
            // Enrolment is charged against a ladder of its own and never against
            // the shared second-factor counter: somebody enrolling an
            // authenticator whose phone clock is wrong is not an attacker, and
            // must not be able to fill the ladder that guards the factors their
            // account already holds.
            $enrolling
                ? $this->guard->chargeEnrolment($identityId)
                : $this->guard->chargeFactor($identityId);
        }

        // One SELECT on every path, including when there is no pending session
        // at all. `null` here is the same absence as a missing row.
        $factor = $identityId === null ? null : $this->factorFor($identityId);

        // The comparison, with its three computations and its dummy secret, is
        // `TotpAttempt`'s: it is the half of an attempt that is the same on every
        // surface that checks a code.
        $matched = $this->attempts->matchedStep($factor, $code, $enrolling);

        if ($matched === null || ! $factor instanceof TotpFactor) {
            return false;
        }

        $accepted = $this->accept($factor, $matched, $enrolling);

        if ($accepted) {
            // A passed factor forgets the ladder it was charged against. The one
            // the shared counter keeps is forgotten by any of the five surfaces
            // that check a factor somebody already holds, so signing out and in
            // does not buy a second set of guesses and passing a factor really
            // does clear it.
            $enrolling
                ? $this->guard->clearEnrolment($factor->identity_id)
                : $this->guard->clearFactor($factor->identity_id);
        }

        return $accepted;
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

                if (! $this->attempts->advance($factor, $step, confirming: $enrolling, now: $now)) {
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
     *
     * Through {@see TotpAttempt} since task T17 PR B, so that both surfaces read
     * the row the same way.
     */
    private function factorFor(int $identityId): ?TotpFactor
    {
        return $this->attempts->factorFor($identityId);
    }

    private function landlord(): Connection
    {
        return $this->databaseManager->connection(LandlordMigrations::CONNECTION);
    }
}
