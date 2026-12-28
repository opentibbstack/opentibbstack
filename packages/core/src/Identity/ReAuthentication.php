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
use OpenTibbStack\Core\Contracts\ReAuthenticates;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\DriverDiagnosis;
use SensitiveParameter;
use Throwable;

/**
 * Proving again, for a sensitive action (Phase 2 deliverable 13, decision 0026
 * section 13, task T17 PR B).
 *
 * The implementation behind {@see ReAuthenticates}. It is {@see VerifyTotp}'s and
 * {@see VerifyPasskey}'s second surface, asked of a **signed-in** account rather
 * than a pending one, and it shares their comparison and their conditional writes
 * through {@see TotpAttempt} and {@see PasskeyAssertion} rather than by copying
 * them.
 *
 * ## Which account, and never through the guard
 *
 * {@see SignInSession::resolveSignedInIdentity()}, which is the only class that
 * may reach the guard (decision 0022 section 1). It answers three things apart —
 * an id, nobody, and a lookup that failed — and the third matters here: the guard
 * resolves the account through the Eloquent user provider, which is a query on the
 * landlord database, and reading "nobody" where the truth is "I could not look"
 * would answer a correct code with "that code is not correct". So a failed lookup
 * throws {@see ReAuthenticationUnavailable} and nothing is written.
 *
 * No method here takes an identity (AGENTS.md rule 17), and nothing reads the
 * pending state: a signed-in session has none, which is exactly why
 * `PendingSecondFactor::activeIdentityId()` cannot serve this surface and why
 * none of the three pending services was widened to.
 *
 * ## Nothing opens, ends or extends a session
 *
 * No `Auth::login()`, no `ots.session_*` write, and `ots.session_started_at` is
 * never touched. The only session write is the pass itself, through
 * {@see RecentFactor}.
 *
 * ## Per attempt, in this order
 *
 *  1. the signed-in account, and the credential version **this session was
 *     stamped with** ({@see SessionLifetime::version()});
 *  2. the comparison — three code computations against a real or a dummy secret,
 *     or one assertion against the row the submitted credential id names, scoped
 *     to this identity;
 *  3. **one transaction**: the identity row is locked and the stamped version is
 *     compared against it under that lock
 *     ({@see CredentialVersion::matchesLocked()}), then the conditional write
 *     that makes the credential single use, then `identity.reauthenticated`.
 *     Step 3's lock is what closes the window between the session gate's unlocked
 *     comparison, made against the row the guard had already loaded, and this
 *     write;
 *  4. the pass, recorded **after the commit** — a session write is not part of a
 *     database transaction, and rolling one back would leave the pass standing
 *     for a write that did not happen ({@see VerifyTotp}'s rule).
 *
 * If any of step 3 fails, no pass is recorded.
 *
 * ## What is audited
 *
 * `identity.reauthenticated`, inside the same transaction as the write, carrying
 * which **kind** of factor answered and nothing else. The actor is **not** pinned:
 * the person is signed in at that instant, so `Audit\ActorResolver` resolves them
 * from the guard, and a pin that was not needed is a pin somebody copies to a
 * place where it is wrong (decision 0024 section 10). That is
 * `identity.sessions_revoked`'s shape; under the test runner the entry carries the
 * `cli` actor, because the resolver checks the console ahead of the guard and the
 * whole suite runs with `runningInConsole()` true.
 *
 * `identity.passkey_counter_regressed` is written here too, for
 * {@see VerifyPasskey}'s reason: it is the same fact about the same credential,
 * it is bounded by possession of the private key, and the Phase 4 security
 * dashboard reads it.
 *
 * **Every other refusal writes nothing**, which is deliberate and not an
 * oversight — the reasoning tasks T9, T12, T13 and T14 each give. Task T18 owns
 * the bounded failed-attempt record, the rate limit and the lockout counter, and
 * its limiter is keyed on the account so that this surface and the sign-in second
 * factor share one set of guesses.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class ReAuthentication implements ReAuthenticates
{
    /**
     * The audit action this writes. Public because the tests, the audit viewer
     * (Phase 4) and the documentation all name it.
     */
    public const string AUDIT_ACTION = 'identity.reauthenticated';

    /**
     * The audit subject type: the same row `CreateIdentity` writes about.
     */
    public const string AUDIT_SUBJECT = 'identity';

    /**
     * How many bytes of challenge are generated.
     *
     * The figure {@see VerifyPasskey} uses, for the same ceremony.
     */
    private const int CHALLENGE_BYTES = 32;

    /**
     * @param  Closure(): int  $now  The current Unix timestamp, injected so a
     *                               test can freeze it.
     */
    public function __construct(
        private WritesAudit $audit,
        private DatabaseManager $databaseManager,
        private SignInSession $signIn,
        private RecentFactor $recent,
        private SessionLifetime $lifetime,
        private CredentialVersion $version,
        private SecondFactorEnrolment $factors,
        private TotpAttempt $attempts,
        private PasskeyAssertion $assertions,
        private PasskeyCeremonies $ceremonies,
        private SecondFactorLanding $landing,
        private LoginGuard $guard,
        private Closure $now,
    ) {}

    /**
     * {@inheritDoc}
     *
     * @throws ReAuthenticationUnavailable when the signed-in account could not be
     *                                     read.
     */
    public function offersTotp(): bool
    {
        return $this->factors->holdsAConfirmedTotp($this->identityId());
    }

    /**
     * {@inheritDoc}
     *
     * @throws ReAuthenticationUnavailable when the signed-in account could not be
     *                                     read.
     */
    public function passkeyOptions(): ?string
    {
        $identityId = $this->identityId();

        // Both halves of "could a ceremony run here", asked through the one class
        // that owns that rule rather than by reading the flag and the host again:
        // the installation has to have switched passkeys on, and this has to be
        // the host whose name is in every credential already registered.
        if (! $this->landing->passkeysUsable()) {
            return null;
        }

        $existing = $this->assertions->credentialIdsFor($identityId);

        if ($existing === []) {
            return null;
        }

        // random_bytes is the CSPRNG. The banned generators are rand(), mt_rand()
        // and uniqid() (phpstan-disallowed.neon).
        $challenge = random_bytes(self::CHALLENGE_BYTES);

        $this->recent->issueChallenge($challenge, $identityId);

        return $this->ceremonies->requestOptions($challenge, $existing);
    }

    /**
     * {@inheritDoc}
     *
     * @throws ReAuthenticationUnavailable
     */
    public function verifyCode(#[SensitiveParameter] string $code): bool
    {
        $identityId = $this->identityId();

        // The same counter the sign-in second factor is charged against (task T18,
        // decision 0027), keyed on the account and resolved on the server, so that
        // signing out to reach `POST /sign-in/totp` does not buy a second set of
        // guesses. Charged before the three computations and the row lock.
        $this->guard->chargeFactor($identityId);

        $factor = $this->attempts->factorFor($identityId);

        // The comparison, at the same cost whatever the answer, including when
        // there is no row at all.
        $matched = $this->attempts->matchedStep($factor, $code, enrolling: false);

        if ($matched === null || ! $factor instanceof TotpFactor) {
            return false;
        }

        $now = ($this->now)();

        $accepted = $this->audited(
            $identityId,
            VerifyTotp::SECOND_FACTOR,
            fn (): bool => $this->attempts->advance($factor, $matched, confirming: false, now: $now),
        );

        return $accepted === true && $this->recorded($identityId, VerifyTotp::SECOND_FACTOR, $now);
    }

    /**
     * {@inheritDoc}
     *
     * @throws ReAuthenticationUnavailable
     */
    public function verifyPasskey(#[SensitiveParameter] string $response): bool
    {
        $identityId = $this->identityId();

        // The same counter `verifyCode()` is charged against, before the signature
        // is checked and before the `sign_count` swap takes a row lock (task T18,
        // decision 0027). The challenge is consumed after it: a wait that refused
        // the request must leave the page as it was, and taking the challenge
        // first would have spent it.
        $this->guard->chargeFactor($identityId);

        // The challenge is consumed first and unconditionally, whatever happens
        // next, and only this account's challenge is returned.
        $challenge = $this->recent->takeChallenge($identityId);

        if ($challenge === null || ! $this->assertions->acceptableBody($response)) {
            return false;
        }

        $factor = $this->assertions->factorFor($identityId, $response);

        if (! $factor instanceof PasskeyFactor) {
            return false;
        }

        $outcome = $this->assertions->assert($response, $challenge, $identityId, $factor);

        if ($outcome->counterRegressed) {
            return $this->auditedRegression($identityId);
        }

        if (! $outcome->accepted) {
            return false;
        }

        $now = ($this->now)();
        $at = date('Y-m-d H:i:s', $now);

        $accepted = $this->audited(
            $identityId,
            VerifyPasskey::SECOND_FACTOR,
            fn (): bool => $this->assertions->advanceCounter($factor, $outcome->signCount, $at),
        );

        if ($accepted === null) {
            // The credential version no longer matches. **Null, not false**: a
            // stale session is not a counter regression and must not reach the
            // audited refusal below, which means a valid signature over a live
            // challenge against a counter that went backwards
            // (`VerifyPasskey::advance()`'s rule).
            return false;
        }

        if ($accepted) {
            return $this->recorded($identityId, VerifyPasskey::SECOND_FACTOR, $now);
        }

        // The swap affected nothing while the version still matched. Re-read
        // once: a counter now at or above what was offered is a regression the
        // library did not see, because it compared against the row as it was
        // before a concurrent request moved it. Anything else is a lost race,
        // which is refused and audited nowhere.
        if ($this->assertions->regressedAfterSwap($factor, $outcome->signCount)) {
            return $this->auditedRegression($identityId);
        }

        return false;
    }

    /**
     * The signed-in account's id.
     *
     * @throws ReAuthenticationUnavailable when nobody is signed in, and when the
     *                                     lookup failed. The two are one answer
     *                                     here on purpose: no route that reaches
     *                                     this class admits a request without an
     *                                     identity — `ots.central` refuses first —
     *                                     so "nobody" is unreachable, and the
     *                                     fail-closed reading of an unreachable
     *                                     state must not be "refuse the code".
     */
    private function identityId(): int
    {
        // False is a lookup that failed, already reported by the resolver as its
        // diagnosis; null is nobody signed in. One answer for both.
        $signedIn = $this->signIn->resolveSignedInIdentity();

        if (! is_int($signedIn)) {
            throw ReAuthenticationUnavailable::auditFailed();
        }

        return $signedIn;
    }

    /**
     * Lock, compare, write and audit, in one transaction.
     *
     * The identity row is locked first, before anything that decides anything is
     * read or written (decision 0023 section 6): one lock order across the whole
     * identity path. The version compared under it is the one **this session was
     * stamped with** at sign-in, not a value read from a row loaded earlier in
     * the request — so an operator's `ots:set-identity-password` or
     * `ots:reset-identity-factors`, and the person's own sign-out elsewhere, are
     * refused here even when they commit after the session gate had already
     * compared.
     *
     * The entry is written **before** the commit and inside the same transaction
     * as the conditional write, so that a landlord which cannot be written records
     * nothing and spends nothing — task T9's shape for an act that must be
     * audited.
     *
     * @param  Closure(): bool  $write  The conditional write that makes the
     *                                  credential single use. False means
     *                                  replayed, or raced by a request that got
     *                                  there first.
     * @return bool|null True: written and audited. False: the write affected
     *                   nothing. **Null**: the credential version no longer
     *                   matches, which the passkey path has to tell from a failed
     *                   swap, because a stale session must never reach the audited
     *                   counter regression.
     *
     * @throws ReAuthenticationUnavailable
     */
    private function audited(int $identityId, string $method, Closure $write): ?bool
    {
        $stamped = $this->lifetime->version();

        if ($stamped === null) {
            // A session that cannot say which version it was opened against. The
            // gate ends such a session on any route, so this is unreachable; it
            // fails closed rather than comparing nothing.
            return null;
        }

        try {
            return $this->landlord()->transaction(function () use ($identityId, $method, $write, $stamped): ?bool {
                if (! $this->version->matchesLocked($identityId, $stamped)) {
                    return null;
                }

                if (! $write()) {
                    return false;
                }

                $this->audit->write(
                    action: self::AUDIT_ACTION,
                    subjectType: self::AUDIT_SUBJECT,
                    subjectId: (string) $identityId,
                    // Which kind of factor answered, and nothing else. No secret,
                    // no code, no credential id, no label, no step and no counter
                    // (AGENTS.md rules 11 and 12).
                    context: ['second_factor' => $method],
                );

                return true;
            });
        } catch (QueryException $exception) {
            // The entry is reported as its codes rather than as itself, for the
            // reason CreateIdentity gives.
            report(DriverDiagnosis::of($exception));

            throw ReAuthenticationUnavailable::auditFailed();
        } catch (Throwable $exception) {
            report($exception);

            throw ReAuthenticationUnavailable::auditFailed();
        }
    }

    /**
     * Record the pass and answer true.
     *
     * After the transaction has committed, never inside it, for the reason
     * {@see VerifyTotp} gives. The time is the moment the factor was checked,
     * which is the same moment the row was stamped with.
     *
     * The return type exists so a caller reads `return $this->recorded(...)` and
     * cannot forget to record.
     */
    private function recorded(int $identityId, string $method, int $at): bool
    {
        $this->recent->record($identityId, $method, $at);

        // The one success point both paths reach, so the shared second-factor
        // ladder is forgotten in one place (task T18, decision 0027).
        $this->guard->clearFactor($identityId);

        return true;
    }

    /**
     * Record a counter regression and refuse.
     *
     * {@see VerifyPasskey::auditedRegression()}'s shape, and its reason for
     * swallowing a failure: the ceremony is refused either way, and raising it
     * would turn a refused confirmation into a page that says the platform is
     * down.
     */
    private function auditedRegression(int $identityId): bool
    {
        try {
            $this->audit->write(
                action: VerifyPasskey::AUDIT_ACTION_COUNTER_REGRESSED,
                subjectType: self::AUDIT_SUBJECT,
                subjectId: (string) $identityId,
                context: ['second_factor' => VerifyPasskey::SECOND_FACTOR],
            );
        } catch (QueryException $exception) {
            report(DriverDiagnosis::of($exception));
        } catch (Throwable $exception) {
            report($exception);
        }

        return false;
    }

    private function landlord(): Connection
    {
        return $this->databaseManager->connection(LandlordMigrations::CONNECTION);
    }
}
