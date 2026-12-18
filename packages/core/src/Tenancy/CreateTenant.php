<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use Closure;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\ChecksSubdomain;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\DriverDiagnosis;
use OpenTibbStack\Core\Database\TenantDatabaseCredential;
use OpenTibbStack\Core\Database\TenantDatabaseProvisioner;
use OpenTibbStack\Core\Enums\TenantCreationStep;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Exceptions\SubdomainRefused;
use OpenTibbStack\Core\Exceptions\TenantCreationFailed;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Throwable;

/**
 * Creates one tenant: the row, the database, the MySQL account, its grants and
 * the tenant schema (Phase 1 deliverable 4, task T6).
 *
 * The behaviour, with `CreateTenantCommand` as the operator's way in. The split
 * is the same one T5b made between the switch-tenant task and
 * `TenantConnection`: the console is a surface, this is the thing that happens,
 * and the thing that happens is what the isolation harness (task T7) and the
 * platform-admin screen (Phase 5) need without a terminal.
 *
 * ## The order, and why it is this order
 *
 * The tenant row goes in **suspended** and is flipped to **active** last, only
 * once the database, the account, the grants and the migrations have all
 * succeeded. So a tenant that exists is either known to work or known to be
 * offline; there is no window in which a practice could be let in to a database
 * that is not ready.
 *
 * ```
 *  1. normalise and check the subdomain          (nothing written yet)
 *  2. landlord transaction: insert suspended, name the database and account
 *     from the new id, write tenant.creation_started
 *  3. CREATE DATABASE
 *  4. CREATE USER
 *  5. GRANT, on that one database
 *  6. tenant migrations, as the tenant's own account
 *  7. seed defaults: the three built-in roles and their grants (task T5)
 *  8. landlord transaction: state = active, write tenant.created
 * ```
 *
 * Steps 2 and 8 are transactional and carry their audit entry inside the
 * transaction, so a change and its entry land together or not at all. Steps 3
 * to 7 cannot be: MySQL does not roll back DDL, and the tenant schema and its
 * seeded rows live in a different database from the audit log, which means a
 * different connection and a different transaction. That is why there are two
 * entries rather than one — the first says the work started, the second says
 * how it ended, and neither claims an outcome it could not see. Step 7's own
 * entries, one per seeded role, are written by
 * {@see SeedTenantDefaults} after its rows commit, and a failure to write one
 * fails the step, which drops the rows with the tables.
 *
 * ## What a failure leaves behind
 *
 * The row stays `suspended` and is never deleted, the rollback removes what it
 * can — the account, and any tables a half-finished migration left — and the
 * **database is left in place, empty**. No code path here may drop it:
 * `DROP DATABASE` is refused on every guarded connection under every bypass
 * purpose but the test harness's throwaway-database teardown (task T-A1, task
 * T9b), and no code path deletes a tenant database (decision 0008). The orphan
 * detector (task T6a) reports what is left.
 *
 * Because the row survives, so does its subdomain: subdomains are never
 * reissued, and the unique index is what enforces that. A failed creation from
 * step 3 onward therefore spends the name, and the next attempt needs a
 * different one. `TenantCreationFailed` says so in as many words.
 *
 * ## Mass assignment
 *
 * Only `name` and `subdomain` are fillable on the model. Everything this class
 * sets that is infrastructure or lifecycle — `database`, `db_username`,
 * `db_password`, `state` — is set with `forceFill()`, deliberately, in this one
 * file. The model's `$fillable` is not widened, so no request body anywhere can
 * reach those four columns (AGENTS.md rule 17).
 *
 * Internal (decision 0014 section 3).
 */
final class CreateTenant
{
    /**
     * The audit actions this writes. Public because a test, the audit viewer
     * (Phase 4) and the documentation all name them.
     */
    public const string AUDIT_ACTION_STARTED = 'tenant.creation_started';

    public const string AUDIT_ACTION_CREATED = 'tenant.created';

    public const string AUDIT_ACTION_FAILED = 'tenant.creation_failed';

    /**
     * The audit subject type: a kind of thing, not a class name.
     */
    public const string AUDIT_SUBJECT = 'tenant';

    /**
     * Matches the `name` column in the tenants migration.
     */
    public const int MAX_NAME_LENGTH = 190;

    /**
     * @param  Closure(): Tenant  $newTenant  A fresh, unsaved tenant model. A
     *                                        factory rather than a class name so
     *                                        an application that subclasses the
     *                                        published model still gets its own
     *                                        (decision 0014 section 1).
     */
    public function __construct(
        private readonly ChecksSubdomain $subdomains,
        private readonly WritesAudit $audit,
        private readonly TenantDatabaseProvisioner $provisioner,
        private readonly TenantMigrations $migrations,
        private readonly TenantNames $names,
        private readonly DatabaseManager $databaseManager,
        private readonly SeedTenantDefaults $defaults,
        private readonly Closure $newTenant,
    ) {}

    /**
     * Create a tenant, or throw having left the documented state behind.
     *
     * @param  string  $name  The practice name. Treated as encrypted data
     *                        (decision 0015): it is stored and never logged,
     *                        never audited and never put in a message.
     * @param  string  $subdomain  The subdomain, as the operator typed it. It is
     *                             normalised here and checked afterwards.
     *
     * @throws SubdomainRefused when the subdomain is reserved or malformed.
     * @throws TenantCreationFailed when any step fails.
     */
    public function create(string $name, string $subdomain, ?OutputStyle $output = null): Tenant
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw TenantCreationFailed::nameNotStorable(mb_strlen($name), self::MAX_NAME_LENGTH);
        }

        $subdomain = TenantNames::normaliseSubdomain($subdomain);

        // The checker never alters its input and never reports a refusal for a
        // value other than the one it was given, which is why the normalising
        // above happens first and happens here (see ChecksSubdomain).
        $this->subdomains->assert($subdomain);

        $credential = TenantDatabaseCredential::generate();

        $tenant = $this->insertSuspendedRow($name, $subdomain, $credential);

        $id = $tenant->id;
        $database = $tenant->database;
        $account = $tenant->db_username;

        $this->provision($tenant, $id, $database, $account, $credential);

        $this->migrate($tenant, $id, $database, $account, $output);

        $this->seed($tenant, $id, $database, $account);

        $this->activate($tenant, $id, $database, $account);

        return $tenant;
    }

    /**
     * Step 2: the row, suspended, with its names derived from its own id.
     *
     * The two name columns are `NOT NULL UNIQUE` and the id does not exist until
     * the insert, so the insert carries a random placeholder in each and the
     * update that follows replaces both. Both writes and the audit entry are in
     * one transaction, so no other connection ever sees a placeholder and a
     * failed insert leaves nothing at all.
     */
    private function insertSuspendedRow(string $name, string $subdomain, TenantDatabaseCredential $credential): Tenant
    {
        try {
            return $this->landlord()->transaction(function () use ($name, $subdomain, $credential): Tenant {
                $tenant = ($this->newTenant)();

                // forceFill, not fill: `database`, `db_username`,
                // `db_password` and `state` are infrastructure and lifecycle
                // and are not fillable on the model. See the class docblock.
                $tenant->forceFill([
                    'name' => $name,
                    'subdomain' => $subdomain,
                    'database' => TenantNames::placeholder(),
                    'db_username' => TenantNames::placeholder(),
                    'db_password' => $credential->reveal(),
                    'state' => TenantState::Suspended,
                ]);

                $tenant->save();

                $id = $tenant->id;

                $tenant->forceFill([
                    'database' => $this->names->database($id),
                    'db_username' => $this->names->account($id),
                ]);

                $tenant->save();

                $this->audit->write(
                    action: self::AUDIT_ACTION_STARTED,
                    subjectType: self::AUDIT_SUBJECT,
                    subjectId: (string) $id,
                    tenantId: $id,
                    context: [
                        'subdomain' => $subdomain,
                        'database' => $tenant->database,
                        'db_username' => $tenant->db_username,
                    ],
                );

                return $tenant;
            });
        } catch (QueryException $exception) {
            // The transaction has rolled back, so there is no tenant and no
            // name was consumed. The failure is still audited, outside the
            // transaction that disappeared, with no tenant to point at.
            $this->auditFailure(TenantCreationStep::Row, null, $subdomain, null, null, []);

            // The driver's exception is not carried out, only its codes. The
            // statement that failed is the tenants insert, so its bindings are
            // the practice name and the subdomain, and the driver's own message
            // for the commonest cause names the colliding subdomain back
            // (AGENTS.md rules 11 and 12). See DriverDiagnosis.
            throw TenantCreationFailed::atRowInsert(
                self::looksLikeADuplicate($exception)
                    ? 'that subdomain is already taken, and a subdomain is never reissued'
                    : 'the tenant row could not be written',
                DriverDiagnosis::of($exception),
            );
        }
    }

    /**
     * Steps 3 to 5: the database, the account and the grants.
     */
    private function provision(
        Tenant $tenant,
        int $id,
        string $database,
        string $account,
        TenantDatabaseCredential $credential,
    ): void {
        try {
            $this->provisioner->assertDatabaseIsFree($database);
            $this->provisioner->createDatabase($database);
        } catch (Throwable $exception) {
            throw $this->fail(TenantCreationStep::Database, $tenant, $id, $database, $account, [], $exception);
        }

        try {
            $this->provisioner->createAccount($account, $credential);
        } catch (Throwable $exception) {
            throw $this->fail(TenantCreationStep::Account, $tenant, $id, $database, $account, [], $exception);
        }

        try {
            $this->provisioner->grantOnDatabase($database, $account);
        } catch (Throwable $exception) {
            throw $this->fail(
                TenantCreationStep::Grants,
                $tenant,
                $id,
                $database,
                $account,
                $this->rollBack($account, $database, dropTables: false),
                $exception,
            );
        }
    }

    /**
     * Step 6: the tenant schema, written by the tenant's own account.
     */
    private function migrate(Tenant $tenant, int $id, string $database, string $account, ?OutputStyle $output): void
    {
        try {
            $this->migrations->runFor($tenant, $output);
        } catch (Throwable $exception) {
            throw $this->fail(
                TenantCreationStep::Migrations,
                $tenant,
                $id,
                $database,
                $account,
                $this->rollBack($account, $database, dropTables: true),
                $exception,
            );
        }
    }

    /**
     * Step 7: the tenant's defaults, written inside the new database while the
     * tenant is still `suspended`.
     *
     * Phase 1 carried this step as a documented no-op: there were no tenant
     * models, roles or settings to seed and the tenant migration folder was
     * empty. From task T5 it writes the three built-in roles and their
     * permission grants (MASTERPLAN Phase 2 deliverable 15), through the
     * seeding maintenance window decision 0019 grants it.
     *
     * The rollback is the migration step's: the tables go, which takes the
     * seeded rows with them, and the account goes. The database is left in
     * place and empty and the tenant stays `suspended`, so a failure here can
     * never leave a practice reachable with half a permission set — or with a
     * role row no audit entry records.
     */
    private function seed(Tenant $tenant, int $id, string $database, string $account): void
    {
        try {
            $this->defaults->seed($tenant);
        } catch (Throwable $exception) {
            throw $this->fail(
                TenantCreationStep::Seeding,
                $tenant,
                $id,
                $database,
                $account,
                $this->rollBack($account, $database, dropTables: true),
                $exception,
            );
        }
    }

    /**
     * Step 8: active, and audited as created.
     *
     * Nothing is torn down when this fails. The tenant is complete and working;
     * what is missing is the flip, and a platform admin can make it with a state
     * command (task T11). Dropping a working tenant's account because an audit
     * row could not be written would be the wrong trade in both directions.
     */
    private function activate(Tenant $tenant, int $id, string $database, string $account): void
    {
        try {
            $this->landlord()->transaction(function () use ($tenant, $id, $database, $account): void {
                $tenant->forceFill(['state' => TenantState::Active]);
                $tenant->save();

                $this->audit->write(
                    action: self::AUDIT_ACTION_CREATED,
                    subjectType: self::AUDIT_SUBJECT,
                    subjectId: (string) $id,
                    tenantId: $id,
                    context: [
                        'subdomain' => $tenant->subdomain,
                        'database' => $database,
                        'db_username' => $account,
                    ],
                );
            });
        } catch (Throwable $exception) {
            throw $this->fail(TenantCreationStep::Activation, $tenant, $id, $database, $account, [], $exception);
        }
    }

    /**
     * Remove what can be removed after a failure, reporting what went.
     *
     * Best effort by design: this runs because something has already gone
     * wrong, and a failure to clean up must not replace the failure that caused
     * it. What could not be removed is recorded instead — in the audit entry,
     * in the exception, and for the orphan detector to find.
     *
     * The database is never dropped. See the class docblock.
     *
     * @return list<string>
     */
    private function rollBack(string $account, string $database, bool $dropTables): array
    {
        $cleaned = [];

        if ($dropTables) {
            try {
                if ($this->provisioner->dropAllTables($database) !== []) {
                    $cleaned[] = 'tables';
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        try {
            $this->provisioner->dropAccount($account);
            $cleaned[] = 'account';
        } catch (Throwable $exception) {
            report($exception);
        }

        return $cleaned;
    }

    /**
     * Audit the failure and build the exception for it.
     *
     * @param  list<string>  $cleaned
     */
    private function fail(
        TenantCreationStep $step,
        Tenant $tenant,
        int $id,
        string $database,
        string $account,
        array $cleaned,
        Throwable $exception,
    ): TenantCreationFailed {
        $this->auditFailure(
            $step,
            $id,
            $tenant->subdomain,
            $database,
            $account,
            $cleaned,
        );

        return TenantCreationFailed::atStep($step, $id, $cleaned, self::safeCause($exception));
    }

    /**
     * The cause an exception may carry out of here.
     *
     * A `QueryException` is replaced by its codes: on these steps it comes from
     * the tenant migrations or from the activation transaction, so its bindings
     * are a tenant's schema or an audit entry, and it names the host and the
     * database whatever the connection's masking setting says (AGENTS.md rules
     * 11 and 12). See DriverDiagnosis.
     *
     * Anything else is kept as it is. The provisioner's own failures are
     * already written for this: they carry the driver's reason read off the
     * `PDOException` underneath and never the statement, and one statement on
     * that path is a credential. Replacing those too would throw away the one
     * sentence that says which MySQL object could not be made.
     *
     * `TenantSeedingRefused` is in that second group for the same reason: it
     * carries ids and a `DriverDiagnosis`, never a role name and never the
     * driver's own message, and it is built that way precisely so it can be
     * carried out of here.
     */
    private static function safeCause(Throwable $exception): Throwable
    {
        return $exception instanceof QueryException
            ? DriverDiagnosis::of($exception)
            : $exception;
    }

    /**
     * Write the `tenant.creation_failed` entry, and never let that write hide
     * the failure it is recording.
     *
     * An audit write that fails here is serious — a tenant was half created and
     * the central log does not say so — but the operator's problem is the
     * original failure, and swallowing it to report a logging problem would
     * leave them debugging the wrong thing. So this reports and logs, and the
     * caller throws `TenantCreationFailed` regardless.
     *
     * The log line carries the step and the tenant id only: no practice name
     * (decision 0015), no credential (rule 12), no context bag.
     *
     * @param  list<string>  $cleaned
     */
    private function auditFailure(
        TenantCreationStep $step,
        ?int $id,
        string $subdomain,
        ?string $database,
        ?string $account,
        array $cleaned,
    ): void {
        try {
            $this->audit->write(
                action: self::AUDIT_ACTION_FAILED,
                subjectType: self::AUDIT_SUBJECT,
                subjectId: $id === null ? null : (string) $id,
                tenantId: $id,
                context: array_filter([
                    'step' => $step->value,
                    'subdomain' => $subdomain,
                    'database' => $database,
                    'db_username' => $account,
                    'cleaned' => $cleaned,
                ], static fn (mixed $value): bool => $value !== null),
            );
        } catch (Throwable $exception) {
            report($exception);

            Log::warning('A tenant creation failure could not be audited.', [
                'step' => $step->value,
                'tenant_id' => $id,
            ]);
        }
    }

    private function landlord(): Connection
    {
        return $this->databaseManager->connection(LandlordMigrations::CONNECTION);
    }

    /**
     * Whether a write failed because a unique index refused it.
     *
     * MySQL reports a duplicate key as SQLSTATE 23000. The subdomain is the only
     * column an operator can collide on — the two name columns are derived from
     * the id and the placeholders are random — so this is a safe thing to say
     * back to them, and it is said as a sentence this class writes rather than
     * as the driver's message, which names the index and the value.
     */
    private static function looksLikeADuplicate(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23000';
    }
}
