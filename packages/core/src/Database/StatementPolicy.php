<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Database;

use Closure;
use OpenTibbStack\Core\Enums\BypassPurpose;
use OpenTibbStack\Core\Enums\StatementVerb;
use OpenTibbStack\Core\Exceptions\StatementRefused;
use RuntimeException;

/**
 * Decides whether one statement may reach the database.
 *
 * The audit log is append-only: no code may update or delete an audit entry
 * (AGENTS.md rule 20). This class is the application-layer half of enforcing
 * that. It is not the whole of it: the database-level half, a MySQL user with
 * no UPDATE or DELETE grant on the audit tables, is decision 0007's rule and
 * lands with the key and audit work in Phases 3 and 4. Until then, and after
 * then as the inner of two walls, every statement the application runs passes
 * through here.
 *
 * What it enforces, for any table registered with protect():
 *
 *  - only a plain SELECT or a plain INSERT, where "plain" means the statement
 *    carries nothing that could change a row that is already there;
 *  - no second statement hiding after a semicolon;
 *  - no upsert, no locking read, no export to a file.
 *
 * And on every guarded connection, whether or not a protected table is named:
 *
 *  - no DROP DATABASE and no DROP SCHEMA, because neither names the tables it
 *    destroys, so no per-table rule can see them coming. The one exception is
 *    the test harness dropping a throwaway tenant database it created: see
 *    permitsTestTenantDatabaseDrop() for the four conditions, all of which
 *    have to hold;
 *  - no PREPARE, EXECUTE, DEALLOCATE PREPARE or CALL, because dynamic SQL and
 *    stored programs hide their tables in a string this class never reads.
 *    Laravel uses PDO prepared statements, which need none of them.
 *
 * Three jobs cannot work under those rules and are not attacks: migrating the
 * table into existence, dropping it between tests, and dropping a throwaway
 * tenant database a test created. Each runs inside bypass() with a key that
 * names its purpose and permits that purpose's verbs and no others. A bypass is
 * never an off-switch: UPDATE, DELETE, REPLACE and TRUNCATE on a protected
 * table are refused under every purpose, as are multi-statement strings,
 * upserts, dynamic SQL and dropping a schema.
 *
 * Reading the statement is StatementText's job; attaching this to the
 * connections is StatementGuard's. This class only decides, which is what
 * makes the decisions testable without a database.
 */
final class StatementPolicy
{
    /**
     * Lowercase substrings that make a statement worth reading properly.
     *
     * The fast path: a statement whose text contains neither a protected
     * table's name nor one of these never reaches StatementText. It is sound in
     * the one direction that matters, because reading a statement can only
     * remove text from it — literals, comments, quoting — so anything the full
     * scan could find as a keyword or an identifier is present in the raw
     * string as a substring. "No substring" therefore means "nothing to find".
     *
     * These five are the keywords of the checks that apply with no protected
     * table named. They are matched as substrings here, so `recall` or a column
     * called `dropped_at` costs a scan that decides nothing; they are matched as
     * whole keywords in the checks themselves, so neither is ever refused.
     *
     * @var list<string>
     */
    private const TRIGGER_SUBSTRINGS = ['drop', 'prepare', 'execute', 'deallocate', 'call'];

    /**
     * The verbs that hide the table they touch inside a string, refused on a
     * guarded connection whatever the statement names.
     *
     * @var list<StatementVerb>
     */
    private const HIDDEN_TABLE_VERBS = [
        StatementVerb::Prepare,
        StatementVerb::Execute,
        StatementVerb::Deallocate,
        StatementVerb::Call,
    ];

    /**
     * The one `DROP DATABASE` statement this class lets through, and only under
     * BypassPurpose::TestTenantDatabaseTeardown in the testing environment.
     *
     * A whole-statement match, not a substring, against the raw statement with
     * nothing trimmed: `\A` and `\z` with the `D` modifier, so a trailing
     * newline is refused where a plain `$` would have accepted one, and so is
     * any other leading or trailing whitespace. One space between each word,
     * exactly one backtick-quoted name, and that name's shape is the suffix the
     * suite uses to recognise its own throwaway databases. Nothing else about
     * the statement is negotiable: no `DROP SCHEMA`, no second name, no second
     * statement, no trailing clause.
     *
     * This is the second of two walls. The first is in
     * OpenTibbStack\Core\Database\TestTenantDatabaseTeardown, which validates
     * the name before any SQL exists. Both have to agree on the backticks,
     * which a test asserts by sending the statement that class builds through
     * this class.
     */
    private const TEST_TENANT_DATABASE_DROP = '~\ADROP DATABASE IF EXISTS `ots_t_\d{1,40}_testing`\z~D';

    /**
     * The four verbs no bypass purpose can ever permit on a protected table,
     * as the statement's verb and anywhere else in it.
     *
     * Nothing legitimate needs them: entries go in and stay as they are. They
     * are exactly what tampering looks like, so they sit here as a ceiling over
     * every purpose rather than as an absence from each purpose's list.
     *
     * @var list<StatementVerb>
     */
    private const NEVER_PERMITTED_VERBS = [
        StatementVerb::Update,
        StatementVerb::Delete,
        StatementVerb::Replace,
        StatementVerb::Truncate,
    ];

    /**
     * Keyword sequences that no mode permits on a protected table.
     *
     * `ON DUPLICATE KEY` is an INSERT that overwrites, which is the hole a
     * verb-only check leaves open. The locking reads are refused because a
     * reader of an append-only table has no rows to lock: a statement asking
     * for a write lock on one is either a mistake or the first half of an
     * update.
     *
     * @var list<string>
     */
    private const NEVER_PERMITTED_PHRASES = [
        'ON DUPLICATE KEY',
        'FOR UPDATE',
        'FOR SHARE',
        'LOCK IN SHARE MODE',
    ];

    /**
     * Keywords that no mode permits on a protected table: the file transfers.
     * An audit row's way out is the audit viewer and the exit archive, not the
     * database server's filesystem.
     *
     * @var list<string>
     */
    private const NEVER_PERMITTED_WORDS = ['OUTFILE', 'DUMPFILE', 'INFILE'];

    /**
     * Keywords permitted on a protected table only inside a bypass, anywhere in
     * the statement rather than only as its verb.
     *
     * Checking them anywhere, and not only in the verb position, is what closes
     * the common table expression holes without parsing the statement:
     * `WITH x AS (SELECT ...) DELETE FROM audit` leads with WITH, and
     * `WITH x AS (SELECT ...) UPDATE audit SET ...` with it. The verb reader in
     * StatementText already looks past the expression; this is the second
     * answer to the same question, from a different direction.
     *
     * @var list<string>
     */
    private const BYPASS_ONLY_WORDS = [
        'CREATE',
        'DROP',
        'ALTER',
        'RENAME',
        'GRANT',
        'REVOKE',
        'LOAD',
        'HANDLER',
        'CALL',
        'PREPARE',
        'EXECUTE',
        'DEALLOCATE',
    ];

    /**
     * The protected tables, keyed by their lowercase name.
     *
     * @var array<string, StatementRule>
     */
    private array $rules = [];

    /**
     * The purpose of the bypass the current call stack is inside, if any.
     */
    private ?BypassPurpose $purpose = null;

    /**
     * How many statements have been read in full rather than waved through by
     * the fast path. Test instrumentation, so the fast path can be proved to be
     * taken rather than assumed.
     */
    private int $scans = 0;

    /**
     * @param  Closure(): string  $environment  The application environment.
     *                                          A closure, not the application
     *                                          itself, so the policy can be
     *                                          unit-tested without booting one.
     */
    public function __construct(private readonly Closure $environment) {}

    /**
     * Register one or more protected tables. Registering the same table twice
     * replaces the earlier rule rather than stacking another one.
     */
    public function protect(StatementRule ...$rules): void
    {
        foreach ($rules as $rule) {
            $this->rules[strtolower($rule->table)] = $rule;
        }
    }

    /**
     * @return list<StatementRule>
     */
    public function rules(): array
    {
        return array_values($this->rules);
    }

    /**
     * Forget every protected table.
     *
     * Only a test needs this, to take its own throwaway table back off the list
     * afterwards, so only a test environment gets it. Anywhere else this would
     * be a one-line way to turn the append-only rule off, which is why it fails
     * loudly instead of being documented as "do not call".
     */
    public function reset(): void
    {
        $environment = ($this->environment)();

        if ($environment !== 'testing') {
            throw new RuntimeException(sprintf(
                'Refusing to clear the statement policy: the environment is [%s], not testing. The '
                .'append-only rule on the audit log (AGENTS.md rule 20) is not switchable at runtime.',
                $environment,
            ));
        }

        $this->rules = [];
    }

    /**
     * Run an operation under a named purpose, which widens what a protected
     * table accepts to that purpose's verbs and no further.
     *
     * Only OpenTibbStack\Core\Console\LandlordMigrations and the test harness
     * may call this; skeleton/tests/Architecture/BypassAllowlistTest.php fails
     * if a third caller appears.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $operation
     * @return TReturn
     */
    public function bypass(BypassKey $key, Closure $operation): mixed
    {
        $previous = $this->purpose;
        $this->purpose = $key->purpose;

        try {
            return $operation();
        } finally {
            $this->purpose = $previous;
        }
    }

    public function scans(): int
    {
        return $this->scans;
    }

    /**
     * Let a statement through, or refuse it.
     *
     * @throws StatementRefused
     */
    public function guard(string $connection, string $sql): void
    {
        if (! $this->mightMatter($sql)) {
            return;
        }

        $this->scans++;

        $text = StatementText::of($sql);
        $verb = $text->verb();

        $this->guardTheConnection($connection, $sql, $text, $verb);

        $rule = $this->ruleFor($text);

        if ($rule === null) {
            return;
        }

        $this->guardTheTable($connection, $rule, $text, $verb);
    }

    /**
     * The checks that hold on a guarded connection whatever the statement
     * names, because neither kind of statement names the table it reaches.
     *
     * @throws StatementRefused
     */
    private function guardTheConnection(
        string $connection,
        string $sql,
        StatementText $text,
        StatementVerb $verb,
    ): void {
        if ($text->containsPhrase('DROP SCHEMA')) {
            throw StatementRefused::dropsADatabase($connection, $verb, $text->sanitized());
        }

        if ($text->containsPhrase('DROP DATABASE') && ! $this->permitsTestTenantDatabaseDrop($sql, $text)) {
            throw StatementRefused::dropsADatabase($connection, $verb, $text->sanitized());
        }

        if (in_array($verb, self::HIDDEN_TABLE_VERBS, true)) {
            throw StatementRefused::hidesItsTable($connection, $verb, $text->sanitized());
        }
    }

    /**
     * The checks that hold for a statement naming a protected table.
     *
     * @throws StatementRefused
     */
    private function guardTheTable(
        string $connection,
        StatementRule $rule,
        StatementText $text,
        StatementVerb $verb,
    ): void {
        $purpose = $this->purpose;
        $allowed = $purpose === null ? $rule->allowedVerbs : $this->verbsPermittedFor($purpose);

        if (! in_array($verb, $allowed, true)) {
            throw StatementRefused::verbNotPermitted($connection, $rule->table, $verb, $allowed, $text->sanitized());
        }

        foreach (self::NEVER_PERMITTED_PHRASES as $phrase) {
            if ($text->containsPhrase($phrase)) {
                throw StatementRefused::constructNotPermitted(
                    $connection, $rule->table, $verb, $phrase, $text->sanitized(),
                );
            }
        }

        foreach (self::NEVER_PERMITTED_WORDS as $word) {
            if ($text->containsWord($word)) {
                throw StatementRefused::constructNotPermitted(
                    $connection, $rule->table, $verb, $word, $text->sanitized(),
                );
            }
        }

        foreach (self::NEVER_PERMITTED_VERBS as $banned) {
            // Inside a bypass, `ON UPDATE` and `ON DELETE` are the referential
            // actions of a column or a foreign key in a migration, not the
            // statement doing either. That is the one place a banned word is
            // read as something else, and it is the only reason this takes an
            // exception at all.
            if ($text->containsWord($banned->value, $purpose === null ? null : 'ON')) {
                throw StatementRefused::constructNotPermitted(
                    $connection, $rule->table, $verb, $banned->value, $text->sanitized(),
                );
            }
        }

        if ($purpose === null) {
            foreach (self::BYPASS_ONLY_WORDS as $word) {
                if ($text->containsWord($word)) {
                    throw StatementRefused::constructNotPermitted(
                        $connection, $rule->table, $verb, $word, $text->sanitized(),
                    );
                }
            }
        }

        if ($text->hasStatementSeparator()) {
            throw StatementRefused::multipleStatements($connection, $rule->table, $verb, $text->sanitized());
        }
    }

    /**
     * Whether this is the one `DROP DATABASE` the policy lets through: the test
     * harness dropping a throwaway tenant database it created (task T9b,
     * accepted proposal 0002).
     *
     * Four conditions, all of them:
     *
     *  1. the call stack is inside a bypass whose purpose is
     *     TestTenantDatabaseTeardown — no other purpose, and not outside a
     *     bypass;
     *  2. the application environment is exactly `testing`, read through the
     *     same closure the rest of this class uses. Outside testing the
     *     permission does not exist at all;
     *  3. the statement carries no second statement;
     *  4. the whole statement is the one shape
     *     {@see self::TEST_TENANT_DATABASE_DROP} describes, so the `_testing`
     *     suffix the suite uses to recognise its own playground is the thing
     *     that authorises the drop.
     *
     * A production tenant database has no `_testing` suffix, so it is
     * unreachable here whatever the purpose or the environment.
     *
     * The raw statement is matched, byte for byte, with nothing trimmed: the
     * only code that may send it builds it with one space between each word and
     * no whitespace around it, so leading or trailing whitespace means the
     * statement came from somewhere else. `\A` and `\z` with the `D` modifier
     * are what refuse it — and with it a trailing newline, which a plain `$`
     * would have accepted.
     */
    private function permitsTestTenantDatabaseDrop(string $sql, StatementText $text): bool
    {
        if ($this->purpose !== BypassPurpose::TestTenantDatabaseTeardown) {
            return false;
        }

        if (($this->environment)() !== 'testing') {
            return false;
        }

        if ($text->hasStatementSeparator()) {
            return false;
        }

        return preg_match(self::TEST_TENANT_DATABASE_DROP, $sql) === 1;
    }

    /**
     * A purpose's verbs, with the four nothing ever permits taken back out, so
     * that a purpose added later cannot widen past the ceiling by listing one.
     *
     * @return list<StatementVerb>
     */
    private function verbsPermittedFor(BypassPurpose $purpose): array
    {
        return array_values(array_filter(
            $purpose->allowedVerbs(),
            static fn (StatementVerb $verb): bool => ! in_array($verb, self::NEVER_PERMITTED_VERBS, true),
        ));
    }

    /**
     * The fast path. See TRIGGER_SUBSTRINGS for why a substring test is enough
     * to decide that a statement has nothing in it worth reading.
     */
    private function mightMatter(string $sql): bool
    {
        $lowercased = strtolower($sql);

        foreach (self::TRIGGER_SUBSTRINGS as $trigger) {
            if (str_contains($lowercased, $trigger)) {
                return true;
            }
        }

        foreach (array_keys($this->rules) as $table) {
            if (str_contains($lowercased, $table)) {
                return true;
            }
        }

        return false;
    }

    private function ruleFor(StatementText $text): ?StatementRule
    {
        foreach ($this->rules as $rule) {
            if ($text->mentions($rule->table)) {
                return $rule;
            }
        }

        return null;
    }
}
