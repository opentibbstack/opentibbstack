<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\DriverDiagnosis;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Models\Landlord\Identity;
use SensitiveParameter;
use Throwable;

/**
 * Creates one central identity: the first thing that ever writes the identities
 * table (Phase 2 deliverable 1, decisions 0004 and 0017, task T2a).
 *
 * The identities migration records the debt this pays: "Task T1 ships this table
 * and its models. Nothing creates, changes or deletes a row… The task that ships
 * the first writer owes an audit entry for every write, through
 * `OpenTibbStack\Core\Contracts\WritesAudit` and in the same transaction as the
 * insert (AGENTS.md rule 18)." This is that writer.
 * `OpenTibbStack\Core\Console\CreateIdentityCommand` is the terminal wrapper in
 * front of it, and owns the conversation; this owns the write, the transaction,
 * the audit and what a failure may say.
 *
 * ## The one deliberate mass-assignment decision
 *
 * `Identity` stays totally guarded — `$guarded = ['*']` with an empty
 * `$fillable` — and this class fills it with `forceFill()`, which is a
 * deliberate, greppable act in one file. That is the shape `CreateTenant` uses
 * for every column an operator must not be able to set from an array, and
 * `AuditLog` uses for an audit entry.
 *
 * Opening `$fillable` instead was considered and rejected on a measurement, not
 * on taste: `$guarded = ['*']` with an empty `$fillable` makes a model *totally
 * guarded*, and `Model::fill()` throws `MassAssignmentException` in that state.
 * Listing even one attribute ends it, and `fill()` then **silently discards**
 * `account_type` instead of refusing it — which is weaker, and which
 * `AccountTypeColumnTest` already pins as a refusal (AGENTS.md rule 27).
 * `forceFill()` bypasses the guard and **not** the cast, so the `AccountType`
 * enum still closes the vocabulary on the way in.
 *
 * ## No password
 *
 * Every identity this creates has `password = null`. The column is nullable for
 * exactly this reason — "a passkey-only account (task T13) and an account that
 * has been invited but has not set one yet… A null password means
 * unauthenticatable by password, which is the correct answer for both" — and
 * nothing in Phase 2 reads a password until task T9 ships central sign-in.
 * Hashing one here is permitted (the framework's `Hash` facade is not a
 * cryptographic primitive, AGENTS.md rule 14) and is not wanted: a credential
 * set now would sit unverified until T9, which is building ahead (rule 1).
 *
 * **The consequence, stated rather than discovered:** an identity created here
 * cannot sign in, and until task T9 ships sign-in *and* a way to set a first
 * password, nothing can give it one. T9 owes that, or every identity created
 * here stays inert.
 *
 * ## The account type is set once
 *
 * It is written with the row and never updated. `Identity` refuses a change on
 * its `updating` event and throws
 * `OpenTibbStack\Core\Exceptions\AccountTypeIsSetOnce`; this class never
 * attempts one, because changing an account type is not a supported operation in
 * Phase 2 (decision 0004: the type decides how someone signs in, so changing it
 * is a privilege change in substance).
 *
 * ## What is audited
 *
 * Two actions. `identity.created` is written **inside the same landlord
 * transaction** as the insert, so neither lands without the other: if the audit
 * write fails, the identity does not exist. `identity.create_refused` is written
 * outside the transaction that has just rolled back, or it would roll back with
 * it — the shape `ChangeTenantState` uses.
 *
 * `writeTolerantly()` is deliberately not used: that allowlist is
 * `ots:migrate-landlord` alone and
 * `skeleton/tests/Architecture/TolerantAuditWriteAllowlistTest.php` fails if a
 * second caller appears.
 *
 * **No address reaches an audit entry.** Not the action, not the subject id, not
 * the context, not the reason. The only column decision 0016 permits an address
 * in is `actor_label`, and in Phase 2 that holds the operating-system account a
 * console command runs as, not an OTS account. `subject_id` is the row id;
 * `tenant_id` is null, because an identity belongs to the platform and not to a
 * practice — a membership is a separate row with its own audit entry (task T2b).
 *
 * ## What a failure may say
 *
 * Never the driver's own message. MySQL's text for error 1062 is built out of
 * the value that collided, and on this table that value is an email address.
 * T12b's `mask_bindings_in_exception_messages` does not help: it masks the
 * bindings Laravel substitutes, not the driver's reason, which
 * `QueryExceptionMaskingTest` proves by watching `no_such_column` survive while
 * the binding is masked. So a `QueryException` from this table is never
 * rendered, never attached and **never passed to `report()`** — the one place
 * `ChangeTenantState` reports a `QueryException`, this reports
 * `DriverDiagnosis::of()` instead, because here the driver's reason is the
 * secret.
 *
 * A duplicate is told apart from a foreign-key failure by the **driver error
 * number** off `errorInfo`, not by the SQLSTATE: MySQL reports both as 23000,
 * and this table will carry more than one constraint as Phase 2 goes on.
 *
 * ## There is no "does it already exist" check before the insert
 *
 * A duplicate is found by letting the unique index refuse the insert, and the
 * colliding row is looked up only afterwards, to name it by `id`. A read-then-
 * write would be the slower answer and the weaker one: two identities created in
 * the same second would both pass the read, and only the index would stop the
 * second — so the index is the check, and a pre-check would merely be a second
 * code path that is right less often. The cost is one consumed auto-increment
 * value per refused attempt, which no one counts.
 *
 * Internal (decision 0014 section 3), so an application's automation runs
 * `ots:create-identity` rather than calling this: the command is the reachable
 * entry point. The MASTERPLAN open item about publishing the tenancy surface in
 * Phase 6 covers this class with it.
 */
final class CreateIdentity
{
    /**
     * The audit actions this writes. Public because the tests, the audit viewer
     * (Phase 4) and the documentation all name them.
     */
    public const string AUDIT_ACTION_CREATED = 'identity.created';

    public const string AUDIT_ACTION_REFUSED = 'identity.create_refused';

    /**
     * The audit subject type: a kind of thing, not a class name.
     */
    public const string AUDIT_SUBJECT = 'identity';

    /**
     * What the audit context says about the credential.
     *
     * A fixed slug rather than a boolean under a key like `has_password`:
     * `AuditContext` refuses any key holding the word `password` at any depth,
     * which is the right refusal and not one to work around with a spelling.
     */
    public const string CREDENTIAL_NONE = 'none';

    /**
     * MySQL's error number for a duplicate key.
     */
    public const int DUPLICATE_KEY = 1062;

    public function __construct(
        private readonly WritesAudit $audit,
        private readonly DatabaseManager $databaseManager,
    ) {}

    /**
     * Create one identity, or throw having written nothing.
     *
     * @param  string  $address  A normalised address that has already passed
     *                           {@see EmailAddressInput}. Resolved on the server
     *                           by the caller and never printed back.
     * @param  AccountType  $type  Stated explicitly by the caller. The column is
     *                             NOT NULL with no default, and this is written
     *                             once and never changed.
     *
     * @throws IdentityCreationRefused when no identity was created.
     */
    public function create(#[SensitiveParameter] string $address, AccountType $type): Identity
    {
        try {
            return $this->landlord()->transaction(function () use ($address, $type): Identity {
                $identity = new Identity;

                // forceFill, not fill: see the class docblock. The cast still
                // closes the account-type vocabulary, and the email mutator
                // still normalises — this address has been normalised already,
                // and that normalisation is idempotent.
                $identity->forceFill([
                    'email' => $address,
                    'password' => null,
                    'account_type' => $type,
                ]);

                $identity->save();

                $this->audit->write(
                    action: self::AUDIT_ACTION_CREATED,
                    subjectType: self::AUDIT_SUBJECT,
                    subjectId: (string) $identity->id,
                    context: [
                        'account_type' => $type->value,
                        'credential' => self::CREDENTIAL_NONE,
                    ],
                );

                return $identity;
            });
        } catch (QueryException $exception) {
            throw $this->refuse($exception, $address, $type);
        }
    }

    /**
     * Turn a database failure into a refusal, having audited it.
     *
     * Audited **outside** the transaction that has just rolled back, or the
     * entry would roll back with it — the shape `ChangeTenantState` uses.
     *
     * The exception itself goes no further than this method. What leaves is a
     * sentence this class writes plus `DriverDiagnosis`'s pair of codes, and
     * nothing is reported to the log: see the class docblock for why the
     * driver's own message is the secret on this table.
     */
    private function refuse(
        QueryException $exception,
        #[SensitiveParameter] string $address,
        AccountType $type,
    ): IdentityCreationRefused {
        $refusal = DriverDiagnosis::errorNumber($exception) === self::DUPLICATE_KEY
            // The row is looked up *after* the index has refused the insert, so
            // the operator is told which identity they collided with. Null is
            // the honest answer when that row has gone again in between, which
            // is a race rather than a state this can resolve.
            ? IdentityCreationRefused::duplicateEmail($this->existingId($address))
            : IdentityCreationRefused::writeFailed(DriverDiagnosis::of($exception));

        $this->auditRefusal($type, $refusal->refusal);

        return $refusal;
    }

    /**
     * Record a refusal, tolerating its own failure.
     *
     * The caller is about to throw the refusal it was given, and a landlord
     * database that cannot be reached must not replace that refusal with a
     * different exception — the operator would then be told the wrong thing. So
     * this reports and carries on, the shape `ChangeTenantState` and
     * `TenantWriteGate` use. A `QueryException` is reported as its codes rather
     * than as itself, for the reason in the class docblock.
     */
    private function auditRefusal(AccountType $type, IdentityCreationRefusal $refusal): void
    {
        try {
            $this->audit->write(
                action: self::AUDIT_ACTION_REFUSED,
                subjectType: self::AUDIT_SUBJECT,
                context: [
                    'account_type' => $type->value,
                    'refusal' => $refusal->value,
                ],
            );
        } catch (QueryException $exception) {
            report(DriverDiagnosis::of($exception));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The id of the identity that already holds this address, if there is one.
     *
     * Through `forEmail`, which is the one lookup that folds the address the
     * same way the write did (decision 0017). Only the id is selected: nothing
     * here needs the row, and a model would carry the address into memory for no
     * reason.
     */
    private function existingId(#[SensitiveParameter] string $address): ?int
    {
        // Called statically rather than on a builder: `forEmail` is a model
        // scope, and reaching it through `query()` is a dynamic call to a static
        // method, which the strict analysis rules refuse.
        $id = Identity::forEmail($address)->value('id');

        return is_int($id) ? $id : null;
    }

    private function landlord(): Connection
    {
        return $this->databaseManager->connection(LandlordMigrations::CONNECTION);
    }
}
