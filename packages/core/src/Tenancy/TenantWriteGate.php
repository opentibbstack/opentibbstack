<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use Closure;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\InspectsStatements;
use OpenTibbStack\Core\Database\StatementText;
use OpenTibbStack\Core\Enums\StatementVerb;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Exceptions\TenantWriteRefused;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Models\Tenant\Role;
use Throwable;

/**
 * Refuses a write to a tenant whose state does not permit one (decision 0008,
 * Phase 1 deliverable 7, task T10).
 *
 * Decision 0008's rule for coders is "`read-only` is enforced on the server for
 * every write path, not only in the UI". This is that enforcement, and it is one
 * check rather than one per path.
 *
 * ## Why it sits on the connection
 *
 * It is an {@see InspectsStatements}, so {@see StatementGuard} runs it from
 * `Connection::beforeExecuting`. Laravel calls those callbacks at the top of
 * `Connection::run()`, which `select()`, `insert()`, `update()`, `delete()`,
 * `statement()`, `affectingStatement()` and `unprepared()` all go through. So
 * every Eloquent save, every query-builder write, every schema change and every
 * raw statement aimed at a tenant's database passes here, from a request, a
 * Livewire action, a procedural page (Phase 5), a queued job, a console command
 * or a scheduled run.
 *
 * Nothing opts in, so nothing can forget. **A write path that never heard of
 * this class is still refused**, which is the property a check written into each
 * path cannot have.
 *
 * What it cannot see, recorded rather than left to be discovered:
 *
 *  - `beginTransaction()`, `commit()` and `rollBack()` reach PDO directly rather
 *    than through `run()`. Harmless: no row changes without a statement.
 *  - Redis — the cache, the session, the queue and the migration lock. Those are
 *    not tenant data writes, and a read-only practice needs all four to stay
 *    readable; see `skeleton/README.md`.
 *  - A statement on the landlord or provisioning connection. The tenant row's own
 *    state transitions and the central audit entry are landlord writes, and
 *    refusing them would make a state irreversible and silence the log.
 *
 * ## What it refuses, in order
 *
 *  1. Nothing at all, unless the connection is the tenant connection.
 *  2. Nothing at all, if the current tenant's state permits writes. **An active
 *     tenant is never restricted by this class**, which is also why the
 *     maintenance windows below can only ever add permission.
 *  3. Any string holding more than one statement. The gate reads the verb of the
 *     first statement, and `unprepared()` reaches `PDO::exec()`, which runs them
 *     all — so `select 1; delete from x` is refused on the string rather than on
 *     its first verb. Refused inside the window as well.
 *  4. Nothing, if the statement is a plain SELECT. A practice in read-only is
 *     never cut off from its own records (decision 0008).
 *  5. Everything else — unless the call stack is inside a maintenance window,
 *     of which there are two and whose permitted sets are **disjoint**
 *     (decision 0019). The purpose on the {@see TenantMaintenanceKey} that
 *     opened the window decides which applies.
 *
 *     The **seeding** window permits exactly one shape: a plain
 *     `INSERT ... VALUES` into `roles` or `role_permissions`, with no modifier
 *     between `INSERT` and `INTO`, no schema qualifier on the target, no
 *     `SELECT` at any depth and no `ON DUPLICATE KEY UPDATE`. No DDL, no
 *     DELETE, no `role_assignments`, nothing else at all. See
 *     {@see guardTheSeedWindow()}.
 *
 *     The **schema** window permits a reviewed migration's own statements: CREATE,
 *     ALTER, DROP and RENAME; an INSERT whose target, the identifier after
 *     `INTO`, is the migrator's own table — read with any schema qualifier it
 *     carries, so `migrations.some_table` is a different table and is refused;
 *     a DELETE **only** in its plain
 *     single-table form against that table, `DELETE [LOW_PRIORITY|QUICK|IGNORE]
 *     FROM <migrations>`, with no target list before `FROM` and no `USING` or
 *     `JOIN` at depth zero — because a multi-table DELETE names its targets
 *     before `FROM`, so the table after `FROM` does not say what it deletes
 *     from; and the two literal `SET FOREIGN_KEY_CHECKS` statements Laravel's
 *     MySQL grammar emits. UPDATE is refused under every circumstance, and so is
 *     every verb this class does not name, including the `Other` bucket.
 *
 * Refusing `Other` is the fail-closed direction, and it costs nothing real: every
 * read OTS makes is a SELECT, because Laravel's MySQL schema introspection
 * compiles to `select` on `information_schema` rather than to `SHOW`, and the
 * connector's session `SET`s run through `PDO::exec()` inside the connector,
 * which is not a `run()` and never reaches here.
 *
 * ## The audit entry, and its bound
 *
 * One `tenant.write_refused` entry per **unit of work** — one request, one job,
 * one tenant's turn inside a per-tenant command — not one per refused statement.
 * Without that bound, a client hammering a read-only tenant would write a
 * landlord audit row per attempt. The marker is cleared whenever a tenant is
 * made current or forgotten, which is exactly where a unit of work begins and
 * ends: `ResolveTenant::terminate()` for a request, spatie's per-job
 * make-current and restore for a job, and `TenantIteration` for one tenant's
 * turn.
 *
 * Every refusal is still logged by {@see StatementGuard}, so no refusal is
 * invisible; only the audit row is deduplicated. The audit write is reported and
 * never rethrown, the same shape {@see OpenTibbStack\Core\Queue\TenantJobGate}
 * uses, so a landlord database that cannot be reached can never replace the
 * refusal the caller is about to see with a different exception.
 *
 * Internal (decision 0014 section 3). The exception it throws is published.
 */
final class TenantWriteGate implements InspectsStatements
{
    /**
     * The audit action a refusal writes. Public because the tests, the audit
     * viewer (Phase 4) and the documentation all name it.
     */
    public const string AUDIT_ACTION = 'tenant.write_refused';

    /**
     * The audit subject type: a kind of thing, not a class name.
     */
    public const string AUDIT_SUBJECT = 'tenant';

    /**
     * The verbs a reviewed migration needs on a tenant's own schema, permitted
     * inside the maintenance window and nowhere else.
     *
     * @var list<StatementVerb>
     */
    private const array WINDOW_SCHEMA_VERBS = [
        StatementVerb::Create,
        StatementVerb::Alter,
        StatementVerb::Drop,
        StatementVerb::Rename,
    ];

    /**
     * The verbs permitted inside the window **only** against the migrator's own
     * table: the migrator records a batch row with an INSERT and a rollback
     * removes one with a DELETE.
     *
     * Each has its own test, because the two statements say which table they
     * write to in different places. See {@see permitsRepositoryInsert()} and
     * {@see permitsRepositoryDelete()}.
     *
     * @var list<StatementVerb>
     */
    private const array WINDOW_REPOSITORY_VERBS = [
        StatementVerb::Insert,
        StatementVerb::Delete,
    ];

    /**
     * The words MySQL allows between `DELETE` and `FROM` in the single-table
     * form, and the only things permitted there inside the window.
     *
     * Anything else between the two — an identifier, a quoted identifier, a
     * literal, a comma — means this is the multi-table form, whose targets sit
     * before `FROM` rather than after it. See
     * {@see permitsRepositoryDelete()}.
     *
     * @var list<string>
     */
    private const array DELETE_MODIFIERS = ['LOW_PRIORITY', 'QUICK', 'IGNORE'];

    /**
     * The keywords that make a DELETE multi-table when they appear at depth
     * zero, refused inside the window whatever table `FROM` names.
     *
     * @var list<string>
     */
    private const array MULTI_TABLE_DELETE_WORDS = ['USING', 'JOIN'];

    /**
     * The two statements `Schema::withoutForeignKeyConstraints()` emits, matched
     * as whole strings.
     *
     * Taken verbatim from `Illuminate\Database\Schema\Grammars\MySqlGrammar`:
     * `compileDisableForeignKeyConstraints()` returns
     * `'SET FOREIGN_KEY_CHECKS=0;'` and `compileEnableForeignKeyConstraints()`
     * returns `'SET FOREIGN_KEY_CHECKS=1;'`, trailing semicolon included, no
     * spaces around the `=`.
     *
     * Their verb is `Other`, which the gate refuses, so they are permitted by
     * the string rather than by the verb — the same technique
     * `StatementPolicy::TEST_TENANT_DATABASE_DROP` uses, and for the same
     * reason: a shape nobody can widen. Nothing else shaped like a `SET` gets
     * through, and the trailing semicolon is the statement's last character, so
     * the multi-statement check passes them.
     *
     * @var list<string>
     */
    private const array WINDOW_STATEMENTS = [
        'SET FOREIGN_KEY_CHECKS=0;',
        'SET FOREIGN_KEY_CHECKS=1;',
    ];

    /**
     * The only tables a plain INSERT may name inside the seeding window
     * (decision 0019, bound 2).
     *
     * Two names, here in core and not in a caller's argument, which is what
     * makes the widening bounded: growing this list is a visible diff in core
     * and needs a new decision. `role_assignments` is deliberately absent —
     * seeding creates the built-in roles and their permissions and **no
     * users** — and so is every other table in a practice's database.
     *
     * @var list<string>
     */
    private const array SEED_WINDOW_TABLES = [
        Role::TABLE,
        Role::TABLE_PERMISSIONS,
    ];

    /**
     * The purpose of the maintenance window the call stack is inside, or null
     * when it is inside none.
     *
     * One property rather than one flag per purpose: a statement is inside at
     * most one window, and two booleans could disagree about that.
     */
    private ?string $window = null;

    /**
     * Whether this unit of work has already written its audit entry.
     */
    private bool $recorded = false;

    /**
     * @param  Closure(): string  $migrationsTable  The migrator's own table, from
     *                                              `database.migrations`. A
     *                                              closure so the gate can be
     *                                              built while the application is
     *                                              still assembling its
     *                                              configuration, and so it is
     *                                              read as configured rather than
     *                                              assumed to be `migrations`.
     */
    public function __construct(
        private readonly WritesAudit $audit,
        private readonly Closure $migrationsTable,
    ) {}

    /**
     * Run $work with the maintenance window the key names open, and shut it
     * again.
     *
     * Only {@see TenantMigrations} and {@see SeedTenantDefaults} may call this,
     * each with its own purpose. The window is shut in a `finally`, so work
     * that throws does not leave it open, and it is per-call-stack rather than
     * a counter nobody resets.
     *
     * Nested calls are not a thing either caller does, and the previous value
     * is restored rather than assumed to be null, so a nested call could not
     * shut an outer window early — nor could it leave the outer window reading
     * as the inner one's purpose.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $work
     * @return TReturn
     */
    public function during(TenantMaintenanceKey $key, Closure $work): mixed
    {
        $previous = $this->window;
        $this->window = $key->purpose;

        try {
            return $work();
        } finally {
            $this->window = $previous;
        }
    }

    /**
     * Forget that this unit of work has written its audit entry.
     *
     * Called when a tenant is made current and when one is forgotten, which is
     * where a unit of work begins and ends. See the class docblock.
     */
    public function forgetRecordedRefusal(): void
    {
        $this->recorded = false;
    }

    public function inspect(string $connection, string $sql): void
    {
        if ($connection !== TenantConnection::NAME) {
            return;
        }

        $tenant = Tenant::current();

        if (! $tenant instanceof Tenant) {
            // Unreachable: TenantConnection::refuseWhileBlank() refuses to build
            // this connection while no tenant is current, so there is nothing to
            // run a statement on. Fail closed rather than assume that holds
            // forever.
            $text = StatementText::of($sql);

            throw $this->refuse(TenantWriteRefused::noCurrentTenant(
                $connection,
                $text->verb(),
                $text->sanitized(),
            ));
        }

        $state = $tenant->state;

        if (TenantWorkStates::permitsWrites($state)) {
            return;
        }

        // `id`, not `getKey()`: the published model declares it as an int, which
        // is also what the exception and the audit entry carry.
        $this->guard($connection, $sql, $tenant->id, $state);
    }

    /**
     * Decide one statement for a tenant whose state refuses writes.
     *
     * @throws TenantWriteRefused
     */
    private function guard(string $connection, string $sql, int $tenantId, TenantState $state): void
    {
        $text = StatementText::of($sql);
        $verb = $text->verb();

        if ($text->hasStatementSeparator()) {
            throw $this->refuse(TenantWriteRefused::multipleStatements(
                $connection,
                $verb,
                $tenantId,
                $state,
                $text->sanitized(),
            ));
        }

        if ($verb === StatementVerb::Select) {
            return;
        }

        if ($this->window === null) {
            throw $this->refuse(TenantWriteRefused::stateRefusesWrites(
                $connection,
                $verb,
                $tenantId,
                $state,
                $text->sanitized(),
            ));
        }

        if ($this->window === TenantMaintenanceKey::PURPOSE_SEED) {
            $this->guardTheSeedWindow($connection, $text, $verb, $tenantId, $state);

            return;
        }

        $this->guardTheWindow($connection, $sql, $text, $verb, $tenantId, $state);
    }

    /**
     * Decide one statement inside the seeding window (decision 0019).
     *
     * The window permits **one verb into two tables** and nothing else, so this
     * is a list of conditions a plain INSERT satisfies and every other form
     * fails. It shares nothing with the schema window: no DDL, no
     * `SET FOREIGN_KEY_CHECKS`, no statement against the migrator's own table,
     * no DELETE. Bound 4 of the decision: the two sets are disjoint, so neither
     * purpose can be used to do the other's job.
     *
     * The conditions, all of them:
     *
     *  1. the verb is INSERT — `REPLACE` is its own verb and is refused here
     *     with every other one;
     *  2. nothing sits between `INSERT` and `INTO`, which refuses `INSERT
     *     IGNORE`, `INSERT LOW_PRIORITY` and `INSERT DELAYED` on the statement's
     *     own text rather than on a modifier list somebody can grow;
     *  3. the identifier after `INTO` is one of {@see SEED_WINDOW_TABLES}, read
     *     with any schema qualifier it carries (task T11), so `other.roles` is a
     *     different table and is refused;
     *  4. `VALUES` appears at depth zero — the plain form. This is what refuses
     *     `INSERT ... SELECT` and `INSERT ... SET`;
     *  5. `SELECT` appears nowhere, at **any** depth, so one smuggled into a
     *     `VALUES` expression is refused too;
     *  6. neither `UPDATE` nor the phrase `ON DUPLICATE KEY` appears, because an
     *     `ON DUPLICATE KEY UPDATE` is an UPDATE under another name and UPDATE
     *     is refused under every circumstance.
     *
     * Condition 6 reads whole words: `updated_at` in a column list is the token
     * `UPDATED_AT`, which is not `UPDATE`, and `TenantSeedWindowTest` asserts
     * that rather than leaving it to be rediscovered — a future reading of this
     * rule as a substring search would break seeding everywhere at once.
     *
     * @throws TenantWriteRefused
     */
    private function guardTheSeedWindow(
        string $connection,
        StatementText $text,
        StatementVerb $verb,
        int $tenantId,
        TenantState $state,
    ): void {
        if ($verb !== StatementVerb::Insert) {
            throw $this->refuse(TenantWriteRefused::windowDoesNotPermit(
                $connection,
                $verb,
                $tenantId,
                $state,
                sprintf(
                    'the seeding window permits one verb, a plain INSERT into [%s]. [%s] is not it.',
                    implode('] or [', self::SEED_WINDOW_TABLES),
                    $verb->value,
                ),
                $text->sanitized(),
            ));
        }

        if (! $this->permitsSeedInsert($text)) {
            throw $this->refuse(TenantWriteRefused::windowDoesNotPermit(
                $connection,
                $verb,
                $tenantId,
                $state,
                sprintf(
                    'an INSERT inside the seeding window is permitted only in its plain VALUES form, with no '
                    .'IGNORE and no modifier, with no SELECT and no ON DUPLICATE KEY UPDATE, and only into '
                    .'[%s].',
                    implode('] or [', self::SEED_WINDOW_TABLES),
                ),
                $text->sanitized(),
            ));
        }
    }

    /**
     * Whether an INSERT inside the seeding window is the plain form against one
     * of the two seeded tables. See {@see guardTheSeedWindow()} for each
     * condition and why it is there.
     */
    private function permitsSeedInsert(StatementText $text): bool
    {
        if ($text->tokensBefore('INTO') !== [StatementVerb::Insert->value]) {
            return false;
        }

        if (! in_array($text->identifierAfter('INTO'), self::SEED_WINDOW_TABLES, true)) {
            return false;
        }

        if (! $text->containsWordAtTopLevel('VALUES')) {
            return false;
        }

        if ($text->containsWord('SELECT') || $text->containsWord('UPDATE')) {
            return false;
        }

        return ! $text->containsPhrase('ON DUPLICATE KEY');
    }

    /**
     * Decide one statement inside the schema maintenance window.
     *
     * @throws TenantWriteRefused
     */
    private function guardTheWindow(
        string $connection,
        string $sql,
        StatementText $text,
        StatementVerb $verb,
        int $tenantId,
        TenantState $state,
    ): void {
        if (in_array($sql, self::WINDOW_STATEMENTS, true)) {
            return;
        }

        if (in_array($verb, self::WINDOW_SCHEMA_VERBS, true)) {
            return;
        }

        if (in_array($verb, self::WINDOW_REPOSITORY_VERBS, true)) {
            $table = ($this->migrationsTable)();

            $permitted = $verb === StatementVerb::Insert
                ? $this->permitsRepositoryInsert($text, $table)
                : $this->permitsRepositoryDelete($text, $table);

            if ($permitted) {
                return;
            }

            throw $this->refuse(TenantWriteRefused::windowDoesNotPermit(
                $connection,
                $verb,
                $tenantId,
                $state,
                $verb === StatementVerb::Insert
                    ? sprintf(
                        'an INSERT inside the window is permitted only when its target is the migrator\'s own '
                        .'table [%s].',
                        $table,
                    )
                    : sprintf(
                        'a DELETE inside the window is permitted only in its plain single-table form, '
                        .'DELETE [LOW_PRIORITY|QUICK|IGNORE] FROM [%s]. A multi-table DELETE names its targets '
                        .'before FROM, so the table after FROM does not say what it deletes from.',
                        $table,
                    ),
                $text->sanitized(),
            ));
        }

        throw $this->refuse(TenantWriteRefused::windowDoesNotPermit(
            $connection,
            $verb,
            $tenantId,
            $state,
            sprintf('[%s] is not one of the verbs a migration needs.', $verb->value),
            $text->sanitized(),
        ));
    }

    /**
     * Whether an INSERT inside the window writes to the migrator's own table.
     *
     * An INSERT says its target once, after `INTO`, so the identifier there is
     * the whole answer. A form with no `INTO` at depth zero reports no target
     * and is refused, which is the safe direction.
     *
     * The identifier is reported with any schema qualifier it carries (task
     * T11), so `migrations.some_table` is `migrations.some_table` and not
     * `migrations`. A qualified name is therefore never the migrator's own
     * table, which is what it should be: `database.migrations` is a different
     * table in a different schema, and the migrator never writes one.
     */
    private function permitsRepositoryInsert(StatementText $text, string $table): bool
    {
        return $text->identifierAfter('INTO') === strtolower($table);
    }

    /**
     * Whether a DELETE inside the window is the plain single-table form against
     * the migrator's own table.
     *
     * MySQL has two DELETE forms and they say what they delete from in different
     * places:
     *
     *  - single-table: `DELETE [LOW_PRIORITY|QUICK|IGNORE] FROM t WHERE ...`,
     *    where the table after `FROM` is the target;
     *  - multi-table: `DELETE t1, t2 FROM a JOIN b ...` and
     *    `DELETE FROM t1 USING a JOIN b ...`, where the **targets are the names
     *    before `FROM`**, or the ones `USING` makes the sources of.
     *
     * So "the identifier after `FROM` is the migrations table" is not enough on
     * its own: `DELETE probe FROM migrations JOIN probe ON 1=1` satisfies it and
     * deletes from `probe`. Three conditions, all of them:
     *
     *  1. there is a `FROM` at depth zero;
     *  2. between `DELETE` and that `FROM` there is nothing at all but the
     *     modifiers MySQL allows there — no identifier, quoted identifier,
     *     literal or comma, which is what a target list is made of;
     *  3. neither `USING` nor `JOIN` appears at depth zero. One inside a
     *     subquery belongs to that subquery and is left alone, so a plain
     *     `delete from migrations where batch in (select ...)` still passes.
     *
     * And then the table after `FROM` has to be the migrations table — read
     * with any schema qualifier it carries (task T11), so
     * `delete from migrations.some_table` is not the migrator's own table.
     */
    private function permitsRepositoryDelete(StatementText $text, string $table): bool
    {
        $leading = $text->tokensBefore('FROM');

        if ($leading === null || $leading === []) {
            return false;
        }

        // The verb itself, then modifiers and nothing else.
        if (array_shift($leading) !== StatementVerb::Delete->value) {
            return false;
        }

        foreach ($leading as $word) {
            if (! in_array($word, self::DELETE_MODIFIERS, true)) {
                return false;
            }
        }

        foreach (self::MULTI_TABLE_DELETE_WORDS as $word) {
            if ($text->containsWordAtTopLevel($word)) {
                return false;
            }
        }

        return $text->identifierAfter('FROM') === strtolower($table);
    }

    /**
     * Record a refusal, at most once per unit of work, and hand it back to be
     * thrown.
     *
     * The entry carries the reason, the verb and the state. It does **not**
     * carry the statement: its literals can hold personal or clinical data
     * (`AGENTS.md` rule 11), and an audit context is stored and later displayed.
     * It does not carry the practice name either (decision 0015).
     *
     * `writeTolerantly()` is deliberately not used: that allowlist is
     * `ots:migrate-landlord` alone and
     * `skeleton/tests/Architecture/TolerantAuditWriteAllowlistTest.php` fails if
     * a second caller appears.
     */
    private function refuse(TenantWriteRefused $refusal): TenantWriteRefused
    {
        if ($this->recorded || $refusal->tenantId === null) {
            return $refusal;
        }

        $this->recorded = true;

        try {
            $this->audit->write(
                action: self::AUDIT_ACTION,
                subjectType: self::AUDIT_SUBJECT,
                subjectId: (string) $refusal->tenantId,
                tenantId: $refusal->tenantId,
                context: [
                    'verb' => $refusal->verb->value,
                    'state' => $refusal->state?->value,
                    'connection' => $refusal->connection,
                ],
            );
        } catch (Throwable $exception) {
            report($exception);
        }

        return $refusal;
    }
}
