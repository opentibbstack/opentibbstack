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
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\DriverDiagnosis;
use OpenTibbStack\Core\Models\Landlord\Identity;
use SensitiveParameter;

/**
 * Takes one account's second factors away (Phase 2 deliverable 5, decision 0023
 * section 9, task T14).
 *
 * The debt decisions 0020 and 0021 both record. Decision 0020: "an identity that
 * loses its authenticator has no recovery path until task T14 ships recovery
 * codes, and no operator command clears a factor." Decision 0021: "an
 * installation that turns passkeys off while an identity holds only passkeys
 * leaves that person unable to complete sign-in without an operator." This is
 * that operator's way in.
 *
 * `OpenTibbStack\Core\Console\ResetIdentityFactorsCommand` is the terminal
 * wrapper in front of it and owns the conversation — the reason, the typed
 * confirmation, the hidden address prompt; this owns the write, the lock, the
 * transaction, the audit and what a failure may say.
 *
 * ## All of it, or none of it
 *
 * One landlord transaction, and the identity row is locked **first**, before any
 * factor or code row is read or written (decision 0023 section 6): one lock order
 * across the whole identity path, so this cannot deadlock against an enrolment or
 * a code creation that is holding the same row.
 *
 * Inside it: the authenticator row, every passkey and every recovery code are
 * deleted, the password is set to null and the credential version is raised, and
 * the whole thing is audited. The password goes in the **same** transaction as
 * the factors, so there is no instant at which the account has a password and no
 * second factor — which matters, because that instant is one a password holder
 * could sign in through.
 *
 * ## Why the password is taken away at all
 *
 * An account whose factors have been reset must not be reachable by anybody
 * holding the old password, including the person who asked for the reset and
 * including the operator who ran this. Nulling it makes the next step explicit:
 * an operator sets a new password with `ots:set-identity-password` and hands it
 * over, and the person enrols again. {@see SignInSession::complete()} already
 * refuses a null password, which is also what makes this land on a session that
 * is in the middle of signing in.
 *
 * ## The version is raised in SQL
 *
 * `increment()` over the column name, with the password nulled as the same
 * statement's extra value: one `UPDATE`, parameterised, naming a constant column
 * and taking nothing from input (AGENTS.md rule 21). Never a read-modify-write,
 * which would lose a concurrent raise — the one thing this counter must not do.
 *
 * ## The audited counts are the deleted counts
 *
 * Decision 0023 section 9. The command prints a summary before it asks for
 * confirmation; this writes what the `DELETE`s actually affected. A row that
 * appeared or vanished between the two is counted as it was, because the audit
 * entry is the record and the summary is a courtesy.
 *
 * ## What is audited
 *
 * One action, `identity.factors_reset`, inside the transaction, with the
 * operator's reason and the three counts. No address, no device label, no
 * credential id, no selector and no code reaches an entry: `subject_id` is the
 * row id and `tenant_id` is null, because an identity belongs to the platform and
 * not to a practice. The actor is whatever `Audit\ActorResolver` makes of a
 * console process, which is the `cli` actor — `Audit\ActingIdentity` is not
 * called and may not be, because decision 0022 section 3 allows exactly one
 * caller and `ActingIdentityAllowlistTest` pins it.
 *
 * `writeTolerantly()` is deliberately not used: that allow-list is
 * `ots:migrate-landlord` alone.
 *
 * Internal (decision 0014 section 3), so an application's automation runs
 * `ots:reset-identity-factors` rather than calling this.
 */
final class ResetIdentityFactors
{
    /**
     * The audit action this writes. Public because the tests, the audit viewer
     * (Phase 4) and the documentation all name it.
     */
    public const string AUDIT_ACTION_RESET = 'identity.factors_reset';

    /**
     * The audit subject type: the same row `CreateIdentity` writes about.
     */
    public const string AUDIT_SUBJECT = 'identity';

    /**
     * @param  Closure(): int  $now  The current Unix timestamp, injected so a
     *                               test can freeze it. The query builder manages
     *                               no timestamps of its own, so `updated_at` is
     *                               written by hand — as a bound value, because
     *                               `Builder::raw()` is banned in
     *                               `skeleton/phpstan-disallowed.neon` and a
     *                               constant expression is not worth an
     *                               exception.
     */
    public function __construct(
        private readonly WritesAudit $audit,
        private readonly DatabaseManager $databaseManager,
        private readonly LoginGuard $guard,
        private readonly KnownBrowsers $browsers,
        private readonly Closure $now,
    ) {}

    /**
     * How many factors and codes this identity holds right now.
     *
     * Read outside any transaction and before the operator is asked to confirm,
     * so it is a courtesy and not a fact this run acts on: {@see reset()} counts
     * what it actually deleted.
     *
     * @return array{totp: int, passkeys: int, recovery_codes: int}
     */
    public function summarise(int $identityId): array
    {
        return [
            'totp' => $this->landlord()->table(TotpFactor::TABLE)
                ->where('identity_id', $identityId)->count(),
            'passkeys' => $this->landlord()->table(PasskeyFactor::TABLE)
                ->where('identity_id', $identityId)->count(),
            'recovery_codes' => $this->landlord()->table(RecoveryCodeFactor::TABLE)
                ->where('identity_id', $identityId)->whereNull('used_at')->count(),
        ];
    }

    /**
     * Remove every second factor, take the password away and raise the version.
     *
     * @param  int  $identityId  Resolved on the server by the caller. An id and
     *                           not an address: an argument is written to the
     *                           shell history and is visible in the process list,
     *                           and an id is safe in both.
     * @param  string  $reason  The operator's reason, required by decision 0007
     *                          for an action of this kind. Stored encrypted like
     *                          every other audit reason.
     * @return array{totp: int, passkeys: int, recovery_codes: int} What was
     *                                                              actually
     *                                                              deleted.
     *
     * @throws IdentityFactorsResetRefused when nothing was changed.
     */
    public function reset(int $identityId, string $reason): array
    {
        try {
            // Read before the transaction and cleared after it: see `cleared()`.
            // Inside the try, so a database that cannot be reached here is
            // diagnosed exactly as one that cannot be reached by the transaction
            // below, rather than throwing a driver exception out of this method
            // with the connection details in its message (AGENTS.md rule 12).
            $address = $this->landlord()->table(Identity::TABLE)->where('id', $identityId)->value('email');

            $counts = $this->landlord()->transaction(function () use ($identityId, $reason): array {
                // The identity row first, and under a lock: see the class
                // docblock. `value()` rather than `first()`, because nothing here
                // needs the row — only that it is there and that it is held.
                $locked = $this->landlord()->table(Identity::TABLE)
                    ->where('id', $identityId)
                    ->lockForUpdate()
                    ->value('id');

                if ($locked === null) {
                    throw IdentityFactorsResetRefused::unknownIdentity($identityId);
                }

                $counts = [
                    'totp' => $this->landlord()->table(TotpFactor::TABLE)
                        ->where('identity_id', $identityId)->delete(),
                    'passkeys' => $this->landlord()->table(PasskeyFactor::TABLE)
                        ->where('identity_id', $identityId)->delete(),
                    'recovery_codes' => $this->landlord()->table(RecoveryCodeFactor::TABLE)
                        ->where('identity_id', $identityId)->delete(),
                ];

                // One UPDATE: the version raised in SQL and the password nulled
                // beside it. See the class docblock for why it is not a
                // read-modify-write.
                $this->landlord()->table(Identity::TABLE)
                    ->where('id', $identityId)
                    ->increment('credential_version', 1, [
                        'password' => null,
                        'updated_at' => date('Y-m-d H:i:s', ($this->now)()),
                    ]);

                $this->audit->write(
                    action: self::AUDIT_ACTION_RESET,
                    subjectType: self::AUDIT_SUBJECT,
                    subjectId: (string) $identityId,
                    reason: $reason,
                    context: $counts,
                );

                return $counts;
            });
        } catch (IdentityFactorsResetRefused $refusal) {
            throw $refusal;
        } catch (QueryException $exception) {
            // Never the driver's own message: see IdentityCreationRefused for why
            // that message is the secret on this table.
            throw IdentityFactorsResetRefused::writeFailed($identityId, DriverDiagnosis::of($exception));
        }

        $this->cleared($identityId, is_string($address) ? $address : null);

        return $counts;
    }

    /**
     * Forget this account's wait ladders and its remembered browsers (task T18,
     * decision 0027).
     *
     * **After the transaction has committed**, because Redis is not in it: a clear
     * inside the transaction would be a clear nothing could undo if the deletes
     * then rolled back.
     *
     * Why it happens at all: this command hands the account back to the person who
     * owns it, with no password at all, and a wait left standing would be a wait on
     * a credential that no longer exists. The remembered browsers go with it, which
     * matters more here than for a password change — the reason an operator runs
     * this is usually that somebody has lost the device, and a machine remembered
     * under the old factors proves nothing about who holds the new ones.
     *
     * The address is read from the identity row, which holds it plain through
     * Phase 2 (decision 0017), and goes no further than the derivation: no address
     * reaches a key, a log line or an audit row.
     *
     * **It cannot throw.** The factors are gone, the password is gone and the
     * audited entry saying so is committed, so a throw here would print a failure
     * for work that succeeded and send the operator to run the command again on an
     * account that no longer has anything to reset.
     * {@see LoginGuard::clearAfterOperatorChange()} holds that rule: a missing
     * derivation key skips the shared ladder and nothing else, with one line
     * naming the setting.
     */
    private function cleared(int $identityId, #[SensitiveParameter] ?string $address): void
    {
        $this->guard->clearAfterOperatorChange(
            $identityId,
            $address,
            $this->browsers->forget($identityId),
        );
    }

    private function landlord(): Connection
    {
        return $this->databaseManager->connection(LandlordMigrations::CONNECTION);
    }
}
