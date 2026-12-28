<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\DriverDiagnosis;
use OpenTibbStack\Core\Models\Landlord\Identity;
use SensitiveParameter;

/**
 * Gives one identity its password (Phase 2 deliverable 3, task T9).
 *
 * The debt `OpenTibbStack\Core\Identity\CreateIdentity` records: "an identity
 * created here cannot sign in, and until task T9 ships sign-in *and* a way to
 * set a first password, nothing can give it one. T9 owes that, or every
 * identity created here stays inert." This is that way.
 *
 * `OpenTibbStack\Core\Console\SetIdentityPasswordCommand` is the terminal
 * wrapper in front of it and owns the conversation; this owns the write, the
 * transaction, the audit and what a failure may say.
 *
 * ## It is not a password reset
 *
 * There is no self-service reset in OTS and no Phase 2 deliverable asks for one
 * (deliverable 14 names password *rules*, task T18). A reset needs a configured
 * mailer, a token table, throttling, its own audit actions and a decision about
 * whether a reset may bypass MFA. Until one exists, an operator sets a password
 * at a terminal, which is why this is reachable only from a command.
 *
 * ## What is hashed, and with what
 *
 * The framework `Hash` service, which is bcrypt here: the skeleton ships no
 * `config/hashing.php`, and Laravel merges its own for a file the application
 * does not ship, so the effective settings are `bcrypt`,
 * `rounds = env('BCRYPT_ROUNDS', 12)` and `verify = true`. The facade is not a
 * cryptographic primitive, so AGENTS.md rule 14 is untouched and
 * `phpstan-disallowed.neon` has no entry for it — the banned list is the
 * `openssl_*`, `sodium_*`, `mcrypt_*` and `hash_hmac` family, plus `md5()` and
 * `sha1()`.
 *
 * The value is checked by {@see PasswordInput} **before** it gets here, and this
 * class checks it again rather than trusting its caller: a credential writer is
 * the wrong place to assume somebody else remembered.
 *
 * ## The update is narrow on purpose
 *
 * One column, through the model, with `forceFill()` — the deliberate,
 * greppable act `CreateIdentity` uses for the same reason: `Identity` stays
 * totally guarded (`$guarded = ['*']`, empty `$fillable`), so a new column added
 * by a later migration is closed by default rather than open until somebody
 * remembers to list it.
 *
 * `account_type` is never touched, and could not be: the model refuses a change
 * on `updating` and again in `performUpdate()`, which is also what covers
 * `saveQuietly()`.
 *
 * ## What is audited
 *
 * One action, `identity.password_set`, written **inside the same landlord
 * transaction** as the update, so neither lands without the other: if the audit
 * write fails, the password does not change. A failure writes nothing — a
 * refused attempt is not an update, nothing happened to record, and the row
 * would otherwise be written outside the transaction that has just rolled back.
 * `writeTolerantly()` is not used: that allowlist is `ots:migrate-landlord`
 * alone and `TolerantAuditWriteAllowlistTest` fails if a second caller appears.
 *
 * **No address and no credential reach an entry.** `subject_id` is the row id;
 * `tenant_id` is null, because an identity belongs to the platform and not to a
 * practice; the context says only that a credential now exists. The context key
 * is `credential` rather than anything spelling `password`, because
 * `AuditContext` refuses a key holding that word at any depth, which is the
 * right refusal and not one to work around with a spelling.
 *
 * **The entry does not say whether this replaced an existing password.** That
 * would be a fact about somebody's credential in a central log that a platform
 * admin reads, and no deliverable needs it. Replacing is permitted and is
 * audited identically.
 *
 * A second entry, `identity.totp_enrolment_discarded`, is written in the same
 * transaction when an **unconfirmed** authenticator enrolment was thrown away;
 * see {@see discardUnconfirmedTotp()}.
 *
 * ## It ends every pending sign-in for this account (task T14)
 *
 * Decision 0023 section 7. The credential version on the row is raised, in SQL,
 * inside this transaction. A pending second-factor session records the version it
 * saw when its password was accepted, so every such session opened before this
 * moment is refused from here on — at the enrolment screen, at both factor POSTs,
 * at the recovery POSTs and at the Continue POST. Without it, somebody who knew
 * the old password would keep a usable ten-minute window after an operator had
 * changed it, which is the window an operator runs this command to close.
 *
 * Internal (decision 0014 section 3), so an application's automation runs
 * `ots:set-identity-password` rather than calling this.
 */
final class SetIdentityPassword
{
    /**
     * The audit action this writes. Public because the tests, the audit viewer
     * (Phase 4) and the documentation all name it.
     */
    public const string AUDIT_ACTION_SET = 'identity.password_set';

    /**
     * The audit subject type: a kind of thing, not a class name. The same
     * subject `CreateIdentity` writes, because it is the same row.
     */
    public const string AUDIT_SUBJECT = 'identity';

    /**
     * What the audit context says about the credential.
     */
    public const string CREDENTIAL_SET = 'set';

    public function __construct(
        private readonly WritesAudit $audit,
        private readonly DatabaseManager $databaseManager,
        private readonly Hasher $hasher,
        private readonly LoginGuard $guard,
        private readonly KnownBrowsers $browsers,
    ) {}

    /**
     * Set one identity's password, or throw having written nothing.
     *
     * @param  int  $identityId  Resolved on the server by the caller. An id and
     *                           not an address: an argument is written to the
     *                           shell history and is visible in the process
     *                           list, and an id is safe in both.
     * @param  string  $password  A value that has already passed
     *                            {@see PasswordInput}. Never logged, never put
     *                            in a message, never audited.
     *
     * @throws IdentityPasswordRefused when the stored password is unchanged.
     */
    public function set(int $identityId, #[SensitiveParameter] string $password): Identity
    {
        $checked = PasswordInput::of($password);

        if (! $checked->isAcceptable()) {
            // Belt and braces over the command, which has already asked. A
            // caller that skipped the check is a caller that would otherwise
            // store an unusable credential. An unacceptable input always carries
            // a refusal; the fallback is there because the type is nullable and
            // not because the null is reachable.
            throw IdentityPasswordRefused::passwordRefused(
                $identityId,
                $checked->refusal ?? PasswordRefusal::Blank,
            );
        }

        $identity = Identity::query()->find($identityId);

        if (! $identity instanceof Identity) {
            throw IdentityPasswordRefused::unknownIdentity($identityId);
        }

        $hash = $this->hasher->make($checked->password);

        try {
            // Read before the transaction and cleared after it: see `cleared()`.
            // Off the query builder rather than the model, which is how
            // {@see ResetIdentityFactors} reads the same value: one habit, and the
            // address never becomes an attribute on an instance this method then
            // passes around.
            //
            // Inside the try, so a database that cannot be reached here is
            // diagnosed exactly as one that cannot be reached by the transaction
            // below, rather than throwing a driver exception out of this method
            // with the connection details in its message (AGENTS.md rule 12).
            $address = $this->landlord()->table(Identity::TABLE)->where('id', $identityId)->value('email');

            $set = $this->landlord()->transaction(function () use ($identity, $identityId, $hash): Identity {
                // The identity row first, before anything else is read or written
                // (decision 0023 section 6): one lock order across the whole
                // identity path, so this cannot deadlock against an enrolment or
                // a code creation holding the same row. `value()` rather than
                // `first()`, because nothing here needs the row — only that it is
                // still there and that it is held.
                if ($this->landlord()->table(Identity::TABLE)
                    ->where('id', $identityId)
                    ->lockForUpdate()
                    ->value('id') === null
                ) {
                    throw IdentityPasswordRefused::unknownIdentity($identityId);
                }

                // forceFill, not fill: see the class docblock. One column.
                $identity->forceFill(['password' => $hash]);

                $identity->save();

                // The credential version, raised in SQL and never from the value
                // on the instance above (decision 0023 sections 6 and 7). This is
                // what refuses every pending second-factor session that was
                // opened before this moment: taking the password away closes the
                // next sign-in and does nothing about the session already
                // standing, which is good for another ten minutes.
                $this->landlord()->table(Identity::TABLE)
                    ->where('id', $identityId)
                    ->increment('credential_version');

                $this->audit->write(
                    action: self::AUDIT_ACTION_SET,
                    subjectType: self::AUDIT_SUBJECT,
                    subjectId: (string) $identity->id,
                    context: ['credential' => self::CREDENTIAL_SET],
                );

                $this->discardUnconfirmedTotp($identityId);

                return $identity;
            });
        } catch (IdentityPasswordRefused $refusal) {
            throw $refusal;
        } catch (QueryException $exception) {
            // Never the driver's own message, and never reported to the log as
            // itself: see IdentityCreationRefused for why that message is the
            // secret on this table.
            throw IdentityPasswordRefused::writeFailed($identityId, DriverDiagnosis::of($exception));
        }

        $this->cleared($identityId, is_string($address) ? $address : null);

        return $set;
    }

    /**
     * Forget this account's wait ladders and its remembered browsers (task T18,
     * decision 0027).
     *
     * **After the transaction has committed**, and that is not a style choice:
     * Redis is not in the transaction, so a clear inside it would be a clear
     * nothing could undo if the write then rolled back.
     *
     * Why it happens at all: an operator who has just typed a new password at a
     * terminal has handed the account back to the person who owns it, and a wait
     * left standing is a new password nobody can use. The remembered browsers go
     * with it, because a browser remembered under the previous credential proves
     * nothing about who holds this one.
     *
     * The address is read from the identity row, which holds it plain through
     * Phase 2 (decision 0017), and goes no further than the derivation: no
     * address reaches a key, a log line or an audit row.
     *
     * **It cannot throw.** The password is set and the entry saying so is
     * committed, so a throw here would print a failure for work that succeeded and
     * send the operator to run the command again.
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

    /**
     * Throw away an unconfirmed time-based enrolment, and audit it.
     *
     * Decision 0023 section 8. A row with a null `confirmed_at` is a secret that
     * was **shown** and never confirmed, and whoever held the old password may
     * have been the one it was shown to. Letting it stand would mean an
     * authenticator app enrolled under the previous credential finishing its
     * setup under the new one.
     *
     * A **confirmed** row is left alone: that is a working second factor, and
     * removing one is `ots:reset-identity-factors`'s job, with a reason and a
     * typed confirmation.
     *
     * The affected-row count decides whether anything is audited, so an account
     * that never started a setup gains no entry. The actor is whatever
     * `Audit\ActorResolver` makes of a console process, which is the `cli` actor:
     * this runs from a command, unlike {@see VerifyPasskey}'s copy of the same
     * action, which runs from a pending session and keeps `system`.
     */
    private function discardUnconfirmedTotp(int $identityId): void
    {
        $discarded = $this->landlord()->table(TotpFactor::TABLE)
            ->where('identity_id', $identityId)
            ->whereNull('confirmed_at')
            ->delete();

        if ($discarded < 1) {
            return;
        }

        $this->audit->write(
            action: VerifyTotp::AUDIT_ACTION_ENROLMENT_DISCARDED,
            subjectType: self::AUDIT_SUBJECT,
            subjectId: (string) $identityId,
            context: ['second_factor' => VerifyTotp::SECOND_FACTOR],
        );
    }

    private function landlord(): Connection
    {
        return $this->databaseManager->connection(LandlordMigrations::CONNECTION);
    }
}
