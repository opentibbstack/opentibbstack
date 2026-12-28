<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Closure;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\VerifiesRecoveryCodes;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\DriverDiagnosis;
use SensitiveParameter;
use Throwable;

/**
 * Recovery codes (Phase 2 deliverable 5, decision 0023, task T14).
 *
 * The implementation behind {@see VerifiesRecoveryCodes}. Everything decided here
 * is decided on the server, once: which account a code belongs to, how much an
 * attempt costs, what makes a code single-use, who may create a set, and what the
 * session is left holding.
 *
 * ## Which account, and never from input
 *
 * {@see PendingSecondFactor::activeIdentityId()}, and nothing else. No method
 * here takes an identity: a caller that could name an account could name somebody
 * else's (AGENTS.md rule 17). A stale pending session answers as no pending
 * session does, because the window is applied there.
 *
 * ## One hash comparison and one SELECT per attempt
 *
 * The selector finds at most one unused row and the verifier is compared against
 * that row's hash — or against {@see DummyCredential} when there is no row, with
 * the answer discarded. So no codes at all, an unknown selector, a wrong
 * verifier, a code already spent, a value that is not a code, an account with no
 * confirmed factor and a session opened before the credentials changed all cost
 * the same.
 *
 * **Every gate is read after the comparison**, never before it, which is the
 * shape {@see VerifyCredentials} uses for the account type: refusing before the
 * hash would make one refusal answer faster than another.
 *
 * A value that is not a code is compared as two empty strings
 * ({@see RecoveryCode::submitted()}): the comparison still runs, and an empty
 * verifier cannot equal a real one.
 *
 * ## A code requires a confirmed second factor
 *
 * Decision 0023 section 2. A recovery code is a way back into an account that has
 * a second factor, never a substitute for enrolling one — and enforcing that only
 * on the page would be hiding a button (AGENTS.md rule 16). The same rule
 * `ChoosesSecondFactor::offersRecovery()` publishes is therefore applied here,
 * after the comparison and at the same cost.
 *
 * ## Single use is decided by the database
 *
 * `UPDATE … WHERE id = ? AND used_at IS NULL`, with the affected-row count
 * checked, in one transaction with the audit entry. A `SELECT` and then an
 * `UPDATE` would let two concurrent POSTs carrying one code both pass; the
 * conditional update makes the database the arbiter. This is the shape
 * {@see VerifyTotp::accept()} and {@see VerifyPasskey::advance()} already use.
 *
 * ## Creating a set
 *
 * Ten codes, hashed **before** the transaction opens — ten bcrypt operations
 * would otherwise hold a landlord transaction and a row lock open for the whole
 * of their cost. Then, inside one transaction: the identity row is locked first
 * (decision 0023 section 6), the credential version is compared under that lock,
 * the replacement rule is re-checked, every existing row for this identity is
 * deleted, ten are inserted, and the creation is audited. Two concurrent
 * creations therefore cannot leave two sets: the second blocks on the lock and
 * then deletes what the first wrote before inserting its own, so exactly ten rows
 * exist at every commit boundary.
 *
 * ## What is audited
 *
 * `identity.recovery_codes_created` when a set is written and
 * `identity.recovery_code_used` when a code is spent, both inside the same
 * landlord transaction as the write, so neither lands without the other.
 * `writeTolerantly()` is deliberately not used: that allow-list is
 * `ots:migrate-landlord` alone and `TolerantAuditWriteAllowlistTest` fails if a
 * second caller appears.
 *
 * **A refused code writes nothing of its own**, which is a deliberate omission and
 * not an oversight — the reasoning tasks T9, T12 and T13 each give. Task T18 wrote
 * the bounded record it owed: one entry when a wait starts or grows
 * ({@see LoginGuard}), never one per attempt.
 *
 * No code, selector, verifier or address reaches an entry, in any column.
 * `subject_id` is the identity's row id and `tenant_id` is null, because an
 * identity belongs to the platform and not to a practice. **The spend entry does
 * not say how many codes are left**: that is a fact about somebody's credentials
 * in a central log that is never pruned, and no deliverable needs it. The actor
 * stays `system` on both, as decision 0022 section 3 sets for anything written
 * from a pending session.
 *
 * ## Nobody is signed in
 *
 * No `Auth::login()`. An accepted code marks the session
 * ({@see PendingSecondFactor::markSecondFactorVerified()}) with the method
 * `recovery` and does nothing else. {@see SignInSession} is the only thing that
 * may read that mark as a reason to call the guard, and it refuses while the
 * account holds no unused code.
 *
 * Internal (decision 0014 section 3).
 */
final class RecoveryCodes implements VerifiesRecoveryCodes
{
    /**
     * The audit actions this writes. Public because the tests, the audit viewer
     * (Phase 4) and the documentation all name them.
     */
    public const string AUDIT_ACTION_CREATED = 'identity.recovery_codes_created';

    public const string AUDIT_ACTION_USED = 'identity.recovery_code_used';

    /**
     * The audit subject type: the same row `CreateIdentity` writes about.
     */
    public const string AUDIT_SUBJECT = 'identity';

    /**
     * What the context says the second factor was, and what the session records
     * as the method.
     */
    public const string SECOND_FACTOR = 'recovery';

    /**
     * The pass methods that may replace a set which still has unused codes
     * (decision 0023 section 5).
     *
     * @var list<string>
     */
    private const array REPLACEMENT_METHODS = [VerifyTotp::SECOND_FACTOR, VerifyPasskey::SECOND_FACTOR];

    /**
     * @param  Closure(): int  $now  The current Unix timestamp, injected so a
     *                               test can freeze it.
     */
    public function __construct(
        private readonly WritesAudit $audit,
        private readonly DatabaseManager $databaseManager,
        private readonly Hasher $hasher,
        private readonly DummyCredential $dummy,
        private readonly PendingSecondFactor $pending,
        private readonly SecondFactorEnrolment $enrolment,
        private readonly CredentialVersion $version,
        private readonly LoginGuard $guard,
        private readonly Closure $now,
    ) {}

    public function isEnrolled(): bool
    {
        $identityId = $this->pending->activeIdentityId();

        return $identityId !== null && $this->unusedCount($identityId) > 0;
    }

    public function mayReplace(): bool
    {
        return in_array($this->pending->secondFactorMethod(), self::REPLACEMENT_METHODS, true);
    }

    /**
     * How many unused codes this identity holds.
     *
     * Public because {@see SecondFactorLanding} asks the same question, and a
     * second copy of "what counts as a usable code" is a second thing to keep in
     * step — the reason {@see SecondFactorEnrolment::holdsAConfirmedFactor()} is
     * public.
     *
     * @param  int  $identityId  Resolved on the server from the pending state,
     *                           never from input (AGENTS.md rule 17).
     */
    public function unusedCount(int $identityId): int
    {
        return $this->landlord()->table(RecoveryCodeFactor::TABLE)
            ->where('identity_id', $identityId)
            ->whereNull('used_at')
            ->count();
    }

    /**
     * {@inheritDoc}
     *
     * @throws SignInUnavailable when the acceptance could not be audited, in
     *                           which case the code was not spent.
     */
    public function verify(#[SensitiveParameter] string $code): bool
    {
        $identityId = $this->pending->activeIdentityId();

        if ($identityId !== null) {
            // Charged before the one bcrypt comparison (task T18, decision 0027),
            // against the same second-factor counter the authenticator and the
            // passkey use: a code is a credential this account already holds, and
            // one counter covers all five surfaces that check one.
            $this->guard->chargeFactor($identityId);
        }

        $submitted = RecoveryCode::submitted($code);

        // One SELECT on every path that reaches this far. `null` here is the same
        // absence as a row nobody holds.
        $row = $identityId === null ? null : $this->unusedRowFor($identityId, $submitted->selector);

        $stored = $row?->code_hash === '' ? null : $row?->code_hash;

        // The one comparison, on every path. Against the stored hash when there
        // is one, against the dummy when there is not.
        $matches = $this->hasher->check($submitted->verifier, $stored ?? $this->dummy->hash());

        if ($row === null || $stored === null || ! $matches || ! $submitted->isWellFormed()) {
            return false;
        }

        // After the comparison, deliberately: see the class docblock. A recovery
        // code is a way back to an account that has a second factor.
        if (! $this->enrolment->holdsAConfirmedFactor($identityId)) {
            return false;
        }

        $spent = $this->spend($row, $identityId);

        if ($spent) {
            // A spent code clears the shared counter, even though decision 0026
            // section 13 refuses a code as a *recent factor*. The two questions
            // differ: recency asks whether somebody proved presence with a strong
            // factor, and this asks whether a credential was presented correctly
            // at all. Sixteen hashed Base32 characters, single use, is not
            // guessing.
            $this->guard->clearFactor($identityId);
        }

        return $spent;
    }

    /**
     * {@inheritDoc}
     *
     * @return list<string>|null
     *
     * @throws SignInUnavailable when the set could not be written or audited, in
     *                           which case the account's previous codes are
     *                           untouched.
     */
    public function createCodes(): ?array
    {
        $identityId = $this->pending->activeIdentityId();

        if ($identityId === null) {
            return null;
        }

        // A password holder may not mint a recovery credential (decision 0023
        // section 3). The pass is read through the one reader, which applies the
        // window and the identity binding of decision 0021 section 6.
        if ($this->pending->secondFactorVerifiedAt() === null) {
            return null;
        }

        // A ceiling and not a ladder (task T18, decision 0027): a set is ten
        // bcrypt hashes, measured at 1.84 s at the shipped rounds, and nothing
        // here is being guessed. Five sets in ten minutes is more than anybody
        // needs and far less than a lever. Counted before the hashing begins.
        $this->guard->ceiling(
            AttemptCounter::CEILING_RECOVERY_CODES_NAME,
            $identityId,
            AttemptCounter::CEILING_RECOVERY_CODES,
        );

        $codes = [];
        $rows = [];
        $at = date('Y-m-d H:i:s', ($this->now)());

        for ($index = 0; $index < RecoveryCode::SET_SIZE; $index++) {
            $code = RecoveryCode::fresh();

            $codes[] = $code->formatted();

            // Hashed out here, before the transaction: see the class docblock.
            $rows[] = [
                'identity_id' => $identityId,
                'selector' => $code->selector,
                'code_hash' => $this->hasher->make($code->verifier),
                'used_at' => null,
                'created_at' => $at,
                'updated_at' => $at,
            ];
        }

        return $this->written($identityId, $codes, $rows);
    }

    /**
     * Write the set, or refuse, in one transaction.
     *
     * @param  list<string>  $codes
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>|null
     *
     * @throws SignInUnavailable
     */
    private function written(
        int $identityId,
        #[SensitiveParameter] array $codes,
        #[SensitiveParameter] array $rows,
    ): ?array {
        try {
            return $this->landlord()->transaction(function () use ($identityId, $codes, $rows): ?array {
                // The identity row first, before any code row is read or written
                // (decision 0023 section 6): one lock order across the whole
                // identity path, so two of these cannot deadlock against each
                // other.
                if (! $this->version->matchesPendingLocked($identityId)) {
                    return null;
                }

                if ($this->unusedCount($identityId) > 0 && ! $this->mayReplace()) {
                    // A recovery code may not mint ten more while the set it came
                    // from still has some left. Re-checked under the lock, not
                    // only on the page.
                    return null;
                }

                $this->landlord()->table(RecoveryCodeFactor::TABLE)
                    ->where('identity_id', $identityId)
                    ->delete();

                $this->landlord()->table(RecoveryCodeFactor::TABLE)->insert($rows);

                $this->audit->write(
                    action: self::AUDIT_ACTION_CREATED,
                    subjectType: self::AUDIT_SUBJECT,
                    subjectId: (string) $identityId,
                    context: ['count' => count($rows)],
                );

                return $codes;
            });
        } catch (QueryException $exception) {
            // The entry is reported as its codes rather than as itself, for the
            // reason CreateIdentity gives, and never with a recovery code in the
            // message.
            report(DriverDiagnosis::of($exception));

            throw SignInUnavailable::auditFailed();
        } catch (Throwable $exception) {
            report($exception);

            throw SignInUnavailable::auditFailed();
        }
    }

    /**
     * Spend one code and audit it, or refuse the attempt.
     *
     * The conditional `UPDATE` is what makes a code single use: see the class
     * docblock.
     *
     * @throws SignInUnavailable
     */
    private function spend(RecoveryCodeFactor $row, int $identityId): bool
    {
        $at = date('Y-m-d H:i:s', ($this->now)());

        try {
            $accepted = $this->landlord()->transaction(function () use ($row, $identityId, $at): bool {
                // The identity row first, before the code row (decision 0023
                // section 6).
                if (! $this->version->matchesPendingLocked($identityId)) {
                    return false;
                }

                $affected = $this->landlord()->table(RecoveryCodeFactor::TABLE)
                    ->where('id', $row->id)
                    ->whereNull('used_at')
                    ->update(['used_at' => $at, 'updated_at' => $at]);

                if ($affected !== 1) {
                    // Spent between the read and here, or raced by another
                    // request that got there first. Nothing was written and
                    // nothing is audited.
                    return false;
                }

                $this->audit->write(
                    action: self::AUDIT_ACTION_USED,
                    subjectType: self::AUDIT_SUBJECT,
                    subjectId: (string) $identityId,
                    context: ['second_factor' => self::SECOND_FACTOR],
                );

                return true;
            });
        } catch (QueryException $exception) {
            report(DriverDiagnosis::of($exception));

            throw SignInUnavailable::auditFailed();
        } catch (Throwable $exception) {
            report($exception);

            throw SignInUnavailable::auditFailed();
        }

        if (! $accepted) {
            return false;
        }

        // After the transaction has committed, not inside it: a session write is
        // not part of a database transaction, and rolling one back would leave
        // the mark standing for a write that did not happen.
        $this->pending->markSecondFactorVerified(self::SECOND_FACTOR);

        return true;
    }

    /**
     * The unused row this selector names, or null.
     *
     * Scoped to the identity, so a code belonging to somebody else is an unknown
     * code here and answers identically. An empty selector matches nothing, and
     * the query runs anyway.
     */
    private function unusedRowFor(int $identityId, string $selector): ?RecoveryCodeFactor
    {
        // `whereNull()` leads the chain, and that order is not cosmetic: the
        // Eloquent builder forwards it to the query builder through `__call`, so
        // reaching it on a builder is a dynamic call to a static method, which the
        // strict analysis rules refuse — the same reason `AddIdentityMembership`
        // calls `lockForUpdate()` on the model and `CreateIdentity` calls
        // `forEmail` statically. Called on the model it is a static call that
        // returns a builder.
        $row = RecoveryCodeFactor::whereNull('used_at')
            ->where('identity_id', $identityId)
            ->where('selector', $selector)
            ->first();

        return $row instanceof RecoveryCodeFactor ? $row : null;
    }

    private function landlord(): Connection
    {
        return $this->databaseManager->connection(LandlordMigrations::CONNECTION);
    }
}
