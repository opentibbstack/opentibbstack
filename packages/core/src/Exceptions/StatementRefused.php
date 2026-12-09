<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Exceptions;

use OpenTibbStack\Core\Enums\StatementVerb;
use RuntimeException;

/**
 * Thrown when the statement policy refuses a statement before it reaches the
 * database.
 *
 * The message carries the connection, the protected table and the verb, and
 * never the statement. An exception message reaches logs, error pages and bug
 * reports, and a refused statement can hold personal or clinical data in its
 * literals, which rule 11 keeps out of all three. The literal-free rewrite is
 * available through sanitizedStatement() for a developer with a debugger in
 * hand; it is deliberately not interpolated into the message.
 *
 * This is published surface: application code catches it (decision 0014
 * section 2).
 */
final class StatementRefused extends RuntimeException
{
    /**
     * @param  string|null  $table  The protected table, or null for a refusal
     *                              that is not about one table — a dropped
     *                              database or dynamic SQL names no table.
     */
    private function __construct(
        public readonly string $connection,
        public readonly ?string $table,
        public readonly StatementVerb $verb,
        public readonly string $reason,
        private readonly string $sanitizedStatement,
    ) {
        parent::__construct(sprintf(
            'Statement refused on connection [%s]: [%s]%s. %s',
            $connection,
            $verb->value,
            $table === null ? '' : sprintf(' on protected table [%s]', $table),
            $reason,
        ));
    }

    /**
     * The verb itself is not on the table's allow-list.
     *
     * @param  list<StatementVerb>  $allowed
     */
    public static function verbNotPermitted(
        string $connection,
        string $table,
        StatementVerb $verb,
        array $allowed,
        string $sanitizedStatement,
    ): self {
        return new self(
            $connection,
            $table,
            $verb,
            sprintf(
                'That table is append-only (AGENTS.md rule 20) and accepts only %s here.',
                implode(', ', array_map(static fn (StatementVerb $v): string => $v->value, $allowed)),
            ),
            $sanitizedStatement,
        );
    }

    /**
     * The verb would be permitted, but the statement is not a plain one: it
     * carries a construct that can change or export existing rows.
     */
    public static function constructNotPermitted(
        string $connection,
        string $table,
        StatementVerb $verb,
        string $construct,
        string $sanitizedStatement,
    ): self {
        return new self(
            $connection,
            $table,
            $verb,
            sprintf(
                'The statement contains [%s]. Only a plain statement is accepted on an append-only table '
                .'(AGENTS.md rule 20).',
                $construct,
            ),
            $sanitizedStatement,
        );
    }

    /**
     * Several statements in one string. The policy reads the verb of the first
     * one, so a second one would travel unread.
     */
    public static function multipleStatements(
        string $connection,
        ?string $table,
        StatementVerb $verb,
        string $sanitizedStatement,
    ): self {
        return new self(
            $connection,
            $table,
            $verb,
            'The string holds more than one statement. Only the first can be read, so the rest are refused '
            .'with it.',
            $sanitizedStatement,
        );
    }

    /**
     * DROP DATABASE and DROP SCHEMA name no table, so no per-table rule can
     * see them coming.
     *
     * One DROP DATABASE is not refused: the test harness dropping a throwaway
     * tenant database it created, under its own purpose, in the testing
     * environment, for one statement shape (task T9b). See StatementPolicy.
     */
    public static function dropsADatabase(
        string $connection,
        StatementVerb $verb,
        string $sanitizedStatement,
    ): self {
        return new self(
            $connection,
            null,
            $verb,
            'Dropping a database or schema would take every protected table in it with no statement naming '
            .'one. The tenant lifecycle is the only code allowed to create and drop a tenant database.',
            $sanitizedStatement,
        );
    }

    /**
     * PREPARE, EXECUTE, DEALLOCATE PREPARE and CALL hide the table behind a
     * string the policy never sees.
     */
    public static function hidesItsTable(
        string $connection,
        StatementVerb $verb,
        string $sanitizedStatement,
    ): self {
        return new self(
            $connection,
            null,
            $verb,
            'Dynamic SQL and stored programs hide the tables they touch, so the policy cannot read them. '
            .'Laravel uses PDO prepared statements, which do not need these.',
            $sanitizedStatement,
        );
    }

    /**
     * The refused statement with every string and numeric literal replaced by
     * a question mark, for a developer tracking down where it came from.
     *
     * Never log this. It is literal-free by construction, but it still shows
     * which columns were touched.
     */
    public function sanitizedStatement(): string
    {
        return $this->sanitizedStatement;
    }
}
