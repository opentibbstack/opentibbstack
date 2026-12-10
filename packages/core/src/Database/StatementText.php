<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Database;

use OpenTibbStack\Core\Enums\StatementVerb;

/**
 * One SQL statement, read as tokens rather than as a string.
 *
 * The statement policy has to answer three questions about a statement before
 * it runs: which verb it leads with, whether it names a protected table, and
 * whether it carries a construct that could change existing rows. Asking those
 * questions of the raw string with regular expressions is how a guard like this
 * gets walked around: a comment in the middle of a keyword, a table name inside
 * a string literal, a second statement after a semicolon, an identifier in
 * backticks that happens to spell a keyword.
 *
 * So the string is scanned once, character by character, into tokens that know
 * what they are. After that the questions are cheap and there is nothing left
 * to hide behind:
 *
 *  - string and numeric literals become a single `?` token, so a table name or
 *    a semicolon inside quoted data can never be read as code;
 *  - line comments and block comments are dropped, so a block comment wedged
 *    between DELETE and FROM still reads as a DELETE;
 *  - a MySQL executable comment, the block comment whose opening marker ends in
 *    an exclamation mark, is kept and its contents are scanned as code, because
 *    that is what the server does with them. Dropping one the way an ordinary
 *    comment is dropped would be the hole;
 *  - backtick-quoted identifiers are unquoted but stay marked as identifiers,
 *    so a column called `update` is never read as the UPDATE keyword, while the
 *    table in `` `landlord_audit` `` is still found;
 *  - parenthesis depth is recorded, so the verb of a statement that begins with
 *    a common table expression is the verb after the expression, not the one
 *    inside it.
 *
 * This class decides nothing. It reports what the statement says, and
 * StatementPolicy decides what to do about it.
 *
 * @phpstan-type Token array{kind: 'word'|'quoted'|'literal'|'punct', text: string, depth: int}
 */
final class StatementText
{
    /**
     * The verbs a statement can lead with after a common table expression.
     *
     * @var list<string>
     */
    private const STATEMENT_VERBS_AFTER_CTE = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE'];

    /**
     * Every word token, uppercased, in order. Quoted identifiers are not here:
     * that is what keeps a column named `update` out of the keyword search.
     *
     * @var list<string>
     */
    private readonly array $words;

    /**
     * The same word tokens as a set, so the common case of "does this keyword
     * appear at all" is a lookup rather than a walk. The policy asks that about
     * twenty times per statement.
     *
     * @var array<string, true>
     */
    private readonly array $wordSet;

    /**
     * The word tokens as one padded string, for phrase searches such as
     * "ON DUPLICATE KEY".
     */
    private readonly string $keywords;

    /**
     * Every identifier the statement could be naming, lowercased, as a set.
     * Both bare words and backtick-quoted identifiers count: either can be a
     * table name.
     *
     * @var array<string, true>
     */
    private readonly array $identifiers;

    /**
     * @param  list<Token>  $tokens
     */
    private function __construct(private readonly array $tokens)
    {
        $words = [];
        $identifiers = [];

        foreach ($tokens as $token) {
            if ($token['kind'] === 'word') {
                $words[] = strtoupper($token['text']);
            }

            if ($token['kind'] === 'word' || $token['kind'] === 'quoted') {
                $identifiers[strtolower($token['text'])] = true;
            }
        }

        $this->words = $words;
        $this->wordSet = array_fill_keys($words, true);
        $this->keywords = $words === [] ? '' : ' '.implode(' ', $words).' ';
        $this->identifiers = $identifiers;
    }

    public static function of(string $sql): self
    {
        return new self(self::tokenise($sql));
    }

    /**
     * The verb this statement leads with.
     *
     * A statement that begins with a common table expression leads with WITH,
     * and the verb that matters is the one after the expression:
     * `WITH x AS (SELECT ...) DELETE FROM audit` is a DELETE. The expression
     * body sits inside parentheses, so the verb is the first statement verb at
     * depth zero.
     */
    public function verb(): StatementVerb
    {
        $words = $this->wordTokens();

        $first = $words[0] ?? null;

        if ($first === null) {
            return StatementVerb::Other;
        }

        if (strtoupper($first['text']) !== 'WITH') {
            return StatementVerb::fromKeyword($first['text']);
        }

        foreach ($words as $token) {
            if ($token['depth'] !== 0) {
                continue;
            }

            if (in_array(strtoupper($token['text']), self::STATEMENT_VERBS_AFTER_CTE, true)) {
                return StatementVerb::fromKeyword($token['text']);
            }
        }

        return StatementVerb::Other;
    }

    /**
     * Does the statement name this table?
     *
     * Matched on identifier tokens, so a schema qualifier
     * (`` `landlord`.`audit` ``), backticks, mixed case and surrounding
     * whitespace all resolve to the same answer, and the name appearing inside
     * a string literal resolves to no.
     *
     * A column that happens to share the table's name counts as a mention. That
     * is an over-match, and it is the safe direction: it refuses a statement
     * nobody needed rather than permitting one nobody read.
     */
    public function mentions(string $table): bool
    {
        return isset($this->identifiers[strtolower($table)]);
    }

    /**
     * Does this keyword appear anywhere outside a literal, a comment and a
     * quoted identifier?
     *
     * @param  string|null  $notPrecededBy  A keyword that makes the match not
     *                                      count, used for the referential
     *                                      actions `ON UPDATE` and `ON DELETE`,
     *                                      which carry a verb's name in a
     *                                      column definition without being that
     *                                      statement.
     */
    public function containsWord(string $word, ?string $notPrecededBy = null): bool
    {
        $needle = strtoupper($word);

        if ($notPrecededBy === null) {
            return isset($this->wordSet[$needle]);
        }

        $exclude = strtoupper($notPrecededBy);
        $previous = null;

        foreach ($this->words as $candidate) {
            if ($candidate === $needle && $previous !== $exclude) {
                return true;
            }

            $previous = $candidate;
        }

        return false;
    }

    /**
     * Does this sequence of keywords appear, ignoring whatever whitespace and
     * comments sat between them? Used for "ON DUPLICATE KEY", "DROP DATABASE"
     * and "LOCK IN SHARE MODE".
     */
    public function containsPhrase(string $phrase): bool
    {
        return str_contains($this->keywords, ' '.strtoupper($phrase).' ');
    }

    /**
     * Does this keyword appear as a word at depth zero?
     *
     * The depth-aware counterpart of {@see containsWord()}. A `JOIN` inside a
     * subquery belongs to that subquery; a `JOIN` at depth zero belongs to the
     * statement itself, and for a DELETE that is the difference between the
     * single-table form and the multi-table one.
     */
    public function containsWordAtTopLevel(string $word): bool
    {
        $needle = strtoupper($word);

        foreach ($this->tokens as $token) {
            if ($token['kind'] === 'word' && $token['depth'] === 0 && strtoupper($token['text']) === $needle) {
                return true;
            }
        }

        return false;
    }

    /**
     * Everything the statement says at depth zero before this keyword, as
     * uppercased text, or null when the keyword is not there at depth zero.
     *
     * Punctuation is left out; every other token kind is in, so a bare word, a
     * backtick-quoted identifier and a literal all appear. That is what makes
     * this usable as "nothing but these keywords sits between the verb and the
     * keyword": a target smuggled in as `` `probe` `` is a quoted token and is
     * reported, where a word-only reading would miss it.
     *
     * Used by the tenant write gate (task T10) to recognise MySQL's multi-table
     * DELETE, whose targets sit **before** `FROM`:
     * `DELETE probe FROM migrations JOIN probe ON ...` deletes from `probe`
     * while the identifier after `FROM` is `migrations`.
     *
     * @return list<string>|null
     */
    public function tokensBefore(string $keyword): ?array
    {
        $needle = strtoupper($keyword);
        $before = [];

        foreach ($this->tokens as $token) {
            if ($token['depth'] !== 0) {
                continue;
            }

            if ($token['kind'] === 'word' && strtoupper($token['text']) === $needle) {
                return $before;
            }

            if ($token['kind'] !== 'punct') {
                $before[] = strtoupper($token['text']);
            }
        }

        return null;
    }

    /**
     * The first identifier after this keyword, lowercased and **including every
     * qualifier it carries**, or null when the keyword is not there or nothing
     * follows it.
     *
     * The table a statement writes to, without parsing the statement: the
     * identifier after `INTO` for an INSERT and after `FROM` for a DELETE. Only
     * depth zero counts, so the `FROM` of a subquery is not mistaken for the
     * statement's own, and quoted identifiers count as well as bare words, so
     * `` `migrations` `` and `migrations` are one answer.
     *
     * ## Why a qualifier is reported rather than dropped (task T11)
     *
     * MySQL lets a statement name a table in another schema — `db.table` — and
     * this used to report the first identifier only, so `migrations.some_table`
     * came back as `migrations`. The tenant write gate compares that answer with
     * the migrator's own table name, so an INSERT or a DELETE aimed at
     * `migrations.some_table` satisfied a check meant for `migrations` and wrote
     * to a different table in a different schema inside the maintenance window.
     *
     * The whole qualified name is therefore reported, joined by dots:
     * `migrations.some_table`. A caller comparing against an unqualified table
     * name stops matching, which is the fail-closed direction, and the answer
     * still says what the statement said rather than hiding it — this class
     * decides nothing. A dot with no identifier after it is reported with its
     * trailing dot for the same reason: a trailing dot must not read as the bare
     * name.
     *
     * A table genuinely called `migrations.probe`, written as one quoted
     * identifier, reports the same string as the qualified pair. That is
     * correct for every caller there is: neither is the migrator's own table.
     *
     * Used by the tenant write gate (task T10) to permit an INSERT or a DELETE
     * on the migrator's own table inside the schema maintenance window, and
     * nothing else there.
     */
    public function identifierAfter(string $keyword): ?string
    {
        $needle = strtoupper($keyword);

        // Only depth zero matters here, and the qualifier walk below needs to
        // look at the token *after* the one it is on, so the depth filter runs
        // first and the walk indexes into the result.
        $tokens = array_values(array_filter(
            $this->tokens,
            static fn (array $token): bool => $token['depth'] === 0,
        ));

        $seen = false;

        foreach ($tokens as $index => $token) {
            if ($seen && ($token['kind'] === 'word' || $token['kind'] === 'quoted')) {
                return self::qualifiedNameAt($tokens, $index);
            }

            if ($token['kind'] === 'word' && strtoupper($token['text']) === $needle) {
                $seen = true;
            }
        }

        return null;
    }

    /**
     * Does the string hold more than one statement?
     *
     * A trailing semicolon is one statement with a full stop. A semicolon with
     * anything after it is two, and the policy only ever reads the verb of the
     * first.
     */
    public function hasStatementSeparator(): bool
    {
        $last = count($this->tokens) - 1;

        foreach ($this->tokens as $index => $token) {
            if ($token['kind'] === 'punct' && $token['text'] === ';' && $index !== $last) {
                return true;
            }
        }

        return false;
    }

    /**
     * The statement rebuilt from its tokens, with every literal replaced by a
     * question mark.
     *
     * Literal-free by construction, which is what makes it safe to hand to a
     * developer. It still names columns, so it stays out of logs and out of
     * exception messages (rule 11).
     */
    public function sanitized(): string
    {
        return implode(' ', array_map(
            static fn (array $token): string => $token['kind'] === 'quoted' ? '`'.$token['text'].'`' : $token['text'],
            $this->tokens,
        ));
    }

    /**
     * One identifier at $index, lowercased, with every `.`-joined qualifier
     * that follows it.
     *
     * Walks forward while the next token is a dot and the one after it is an
     * identifier, so `migrations`, `.`, `some_table` becomes
     * `migrations.some_table`. Whitespace is already gone — it is never a token
     * — so `migrations . some_table` reads the same. A dot that is not followed
     * by an identifier is kept, because a trailing dot must not read as the bare
     * name.
     *
     * @param  list<Token>  $tokens  Depth-zero tokens, in order.
     */
    private static function qualifiedNameAt(array $tokens, int $index): string
    {
        $name = strtolower($tokens[$index]['text']);
        $position = $index + 1;

        while (true) {
            $dot = $tokens[$position] ?? null;

            if ($dot === null || $dot['kind'] !== 'punct' || $dot['text'] !== '.') {
                return $name;
            }

            $next = $tokens[$position + 1] ?? null;

            if ($next === null || ($next['kind'] !== 'word' && $next['kind'] !== 'quoted')) {
                return $name.'.';
            }

            $name .= '.'.strtolower($next['text']);
            $position += 2;
        }
    }

    /**
     * @return list<Token>
     */
    private function wordTokens(): array
    {
        return array_values(array_filter(
            $this->tokens,
            static fn (array $token): bool => $token['kind'] === 'word',
        ));
    }

    /**
     * @return list<Token>
     */
    private static function tokenise(string $sql): array
    {
        $tokens = [];
        $length = strlen($sql);
        $position = 0;
        $depth = 0;

        // How many `/*! ... */` comments the scan is currently inside. Their
        // contents are code, so the only thing to do with the markers is step
        // over them.
        $executable = 0;

        while ($position < $length) {
            $char = $sql[$position];

            if (self::isWhitespace($char)) {
                $position++;

                continue;
            }

            if ($char === '#') {
                $position = self::skipLine($sql, $position);

                continue;
            }

            // MySQL reads `--` as a comment only when whitespace or the end of
            // the string follows it. `1--2` is arithmetic, and treating it as a
            // comment would drop code from the scan.
            if ($char === '-' && ($sql[$position + 1] ?? '') === '-'
                && ($position + 2 >= $length || self::isWhitespace($sql[$position + 2]))) {
                $position = self::skipLine($sql, $position);

                continue;
            }

            if ($char === '/' && ($sql[$position + 1] ?? '') === '*') {
                if (($sql[$position + 2] ?? '') === '!') {
                    // An executable comment. Step over `/*!`, step over the
                    // optional version number, and carry on reading the
                    // contents as code.
                    $position += 3;

                    while ($position < $length && ctype_digit($sql[$position])) {
                        $position++;
                    }

                    $executable++;

                    continue;
                }

                $end = strpos($sql, '*/', $position + 2);
                $position = $end === false ? $length : $end + 2;

                continue;
            }

            if ($executable > 0 && $char === '*' && ($sql[$position + 1] ?? '') === '/') {
                $executable--;
                $position += 2;

                continue;
            }

            if ($char === "'" || $char === '"') {
                $position = self::skipString($sql, $position, $char);
                $tokens[] = ['kind' => 'literal', 'text' => '?', 'depth' => $depth];

                continue;
            }

            if ($char === '`') {
                [$position, $identifier] = self::readQuotedIdentifier($sql, $position);
                $tokens[] = ['kind' => 'quoted', 'text' => $identifier, 'depth' => $depth];

                continue;
            }

            if (ctype_digit($char)) {
                // A numeric literal, including the hexadecimal and exponent
                // forms. Only that it was a literal matters, never its value.
                while ($position < $length && (ctype_alnum($sql[$position]) || $sql[$position] === '.')) {
                    $position++;
                }

                $tokens[] = ['kind' => 'literal', 'text' => '?', 'depth' => $depth];

                continue;
            }

            if (self::isWordStart($char)) {
                $start = $position;

                while ($position < $length && self::isWordPart($sql[$position])) {
                    $position++;
                }

                $tokens[] = [
                    'kind' => 'word',
                    'text' => substr($sql, $start, $position - $start),
                    'depth' => $depth,
                ];

                continue;
            }

            if ($char === '(') {
                $tokens[] = ['kind' => 'punct', 'text' => '(', 'depth' => $depth];
                $depth++;
                $position++;

                continue;
            }

            if ($char === ')') {
                $depth = max(0, $depth - 1);
                $tokens[] = ['kind' => 'punct', 'text' => ')', 'depth' => $depth];
                $position++;

                continue;
            }

            $tokens[] = ['kind' => 'punct', 'text' => $char, 'depth' => $depth];
            $position++;
        }

        return $tokens;
    }

    private static function isWhitespace(string $char): bool
    {
        return $char === ' ' || $char === "\t" || $char === "\n" || $char === "\r" || $char === "\0" || $char === "\x0B";
    }

    private static function isWordStart(string $char): bool
    {
        return ctype_alpha($char) || $char === '_' || $char === '$' || ord($char) >= 0x80;
    }

    private static function isWordPart(string $char): bool
    {
        return ctype_alnum($char) || $char === '_' || $char === '$' || ord($char) >= 0x80;
    }

    private static function skipLine(string $sql, int $position): int
    {
        $end = strpos($sql, "\n", $position);

        return $end === false ? strlen($sql) : $end + 1;
    }

    /**
     * Step over a string literal, honouring both ways MySQL escapes the closing
     * quote: a backslash, and the quote doubled.
     */
    private static function skipString(string $sql, int $position, string $quote): int
    {
        $length = strlen($sql);
        $position++;

        while ($position < $length) {
            $char = $sql[$position];

            if ($char === '\\') {
                $position += 2;

                continue;
            }

            if ($char === $quote) {
                if (($sql[$position + 1] ?? '') === $quote) {
                    $position += 2;

                    continue;
                }

                return $position + 1;
            }

            $position++;
        }

        // An unterminated literal. The server will refuse it; the scan treats
        // everything after the opening quote as part of it, which is the
        // reading that hides nothing.
        return $length;
    }

    /**
     * Read a backtick-quoted identifier, honouring a doubled backtick as an
     * escaped one.
     *
     * @return array{0: int, 1: string}
     */
    private static function readQuotedIdentifier(string $sql, int $position): array
    {
        $length = strlen($sql);
        $identifier = '';
        $position++;

        while ($position < $length) {
            if ($sql[$position] === '`') {
                if (($sql[$position + 1] ?? '') === '`') {
                    $identifier .= '`';
                    $position += 2;

                    continue;
                }

                $position++;

                break;
            }

            $identifier .= $sql[$position];
            $position++;
        }

        return [$position, $identifier];
    }
}
