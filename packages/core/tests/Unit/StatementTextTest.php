<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Database\StatementText;
use OpenTibbStack\Core\Enums\StatementVerb;

/*
 * Reading one SQL statement into tokens (task T-A1).
 *
 * Every case here is a way of writing a statement that a regular expression
 * over the raw string would read wrongly: a comment inside a keyword pair, a
 * table name inside quoted data, a semicolon inside quoted data, an identifier
 * in backticks spelling a keyword, an executable comment that the server runs.
 * The statement policy is only as good as this file.
 */

it('reads the verb of a plain statement', function (string $sql, StatementVerb $verb): void {
    expect(StatementText::of($sql)->verb())->toBe($verb);
})->with([
    'select' => ['select * from landlord_audit', StatementVerb::Select],
    'insert' => ['INSERT INTO landlord_audit (action) VALUES (?)', StatementVerb::Insert],
    'update' => ['update landlord_audit set action = ?', StatementVerb::Update],
    'delete' => ["\n\t delete from landlord_audit ", StatementVerb::Delete],
    'truncate' => ['truncate table landlord_audit', StatementVerb::Truncate],
    'leading parenthesis' => ['(select 1) union (select 2)', StatementVerb::Select],
    'unknown' => ['set foreign_key_checks = 0', StatementVerb::Other],
    'empty' => ['', StatementVerb::Other],
]);

it('reads the verb after a common table expression, not the one inside it', function (string $sql, StatementVerb $verb): void {
    // The hole this closes: `WITH x AS (SELECT ...) DELETE FROM audit` leads
    // with WITH and its first keyword inside the parentheses is SELECT.
    expect(StatementText::of($sql)->verb())->toBe($verb);
})->with([
    'cte then delete' => ['with x as (select id from t) delete from landlord_audit where id in (select id from x)', StatementVerb::Delete],
    'cte then update' => ['WITH x AS (SELECT id FROM t) UPDATE landlord_audit SET action = ?', StatementVerb::Update],
    'recursive cte then delete' => ['with recursive x as (select 1) delete from landlord_audit', StatementVerb::Delete],
    'cte then select' => ['with x as (select 1) select * from landlord_audit', StatementVerb::Select],
]);

it('reads nothing inside a string literal as code', function (string $sql): void {
    $text = StatementText::of($sql);

    expect($text->mentions('landlord_audit'))->toBeFalse()
        ->and($text->containsWord('DELETE'))->toBeFalse()
        ->and($text->hasStatementSeparator())->toBeFalse()
        ->and($text->verb())->toBe(StatementVerb::Select);
})->with([
    'single quotes' => ["select * from notes where body = 'delete from landlord_audit; x'"],
    'double quotes' => ['select * from notes where body = "delete from landlord_audit; x"'],
    'doubled quote inside' => ["select * from notes where body = 'it''s delete from landlord_audit; x'"],
    'backslash escaped quote' => ["select * from notes where body = 'a\\' delete from landlord_audit; x'"],
]);

it('drops a line comment', function (string $sql): void {
    $text = StatementText::of($sql);

    expect($text->containsWord('DELETE'))->toBeFalse()
        ->and($text->mentions('landlord_audit'))->toBeFalse();
})->with([
    'double dash' => ["select 1 -- delete from landlord_audit\n"],
    'double dash at the end of the string' => ['select 1 -- delete from landlord_audit'],
    'hash' => ["select 1 # delete from landlord_audit\n"],
]);

it('reads a double dash with no whitespace after it as arithmetic, not a comment', function (): void {
    // MySQL needs whitespace after `--` for a comment. Treating `1--2` as one
    // would drop the rest of the statement from the scan.
    expect(StatementText::of('select 1--2 from landlord_audit')->mentions('landlord_audit'))->toBeTrue();
});

it('drops a block comment and joins what sat around it', function (): void {
    $text = StatementText::of('delete/* nothing to see */from landlord_audit');

    expect($text->verb())->toBe(StatementVerb::Delete)
        ->and($text->mentions('landlord_audit'))->toBeTrue();
});

it('drops an optimiser hint', function (): void {
    $text = StatementText::of('select /*+ max_execution_time(1) */ * from landlord_audit');

    expect($text->verb())->toBe(StatementVerb::Select)
        ->and($text->containsWord('MAX_EXECUTION_TIME'))->toBeFalse()
        ->and($text->mentions('landlord_audit'))->toBeTrue();
});

it('scans an executable comment as code, because the server runs it', function (string $sql): void {
    // The whole point: MySQL executes what is inside a `/*! ... */` comment.
    // Dropping one the way an ordinary comment is dropped is the hole.
    $text = StatementText::of($sql);

    expect($text->verb())->toBe(StatementVerb::Delete)
        ->and($text->mentions('landlord_audit'))->toBeTrue()
        ->and($text->containsWord('DELETE'))->toBeTrue();
})->with([
    'bare' => ['/*!delete from landlord_audit*/'],
    'version prefixed' => ['/*!40101 delete from landlord_audit */'],
    'after a keyword' => ['/*! delete */ from landlord_audit'],
]);

it('keeps the keywords around an executable comment readable as a phrase', function (): void {
    expect(StatementText::of('drop /*!40101 database */ ots_tenant_1')->containsPhrase('DROP DATABASE'))->toBeTrue();
});

it('unquotes a backticked identifier without reading it as a keyword', function (): void {
    $text = StatementText::of('select `update`, `delete` from `landlord_audit`');

    expect($text->verb())->toBe(StatementVerb::Select)
        ->and($text->mentions('landlord_audit'))->toBeTrue()
        ->and($text->containsWord('UPDATE'))->toBeFalse()
        ->and($text->containsWord('DELETE'))->toBeFalse();
});

it('finds the table however it is qualified and quoted', function (string $sql): void {
    expect(StatementText::of($sql)->mentions('landlord_audit'))->toBeTrue();
})->with([
    'bare' => ['delete from landlord_audit'],
    'backticked' => ['delete from `landlord_audit`'],
    'schema qualified' => ['delete from ots_landlord.landlord_audit'],
    'schema qualified and backticked' => ['delete from `ots_landlord`.`landlord_audit`'],
    'mixed case' => ['DELETE FROM LandLord_Audit'],
    'newlines and tabs' => ["delete\n\tfrom\n\t`landlord_audit`"],
]);

it('sees a second statement', function (): void {
    expect(StatementText::of('select 1; delete from landlord_audit')->hasStatementSeparator())->toBeTrue();
});

it('reads a trailing semicolon as the end of one statement', function (string $sql): void {
    expect(StatementText::of($sql)->hasStatementSeparator())->toBeFalse();
})->with([
    'bare' => ['select * from landlord_audit;'],
    'with trailing whitespace' => ["select * from landlord_audit;\n"],
    'with a trailing comment' => ['select * from landlord_audit; -- done'],
]);

it('does not read a semicolon inside quoted data as a separator', function (): void {
    expect(StatementText::of("insert into landlord_audit (note) values ('a; b')")->hasStatementSeparator())
        ->toBeFalse();
});

it('finds a keyword phrase across whitespace and comments', function (string $sql): void {
    expect(StatementText::of($sql)->containsPhrase('ON DUPLICATE KEY'))->toBeTrue();
})->with([
    'plain' => ['insert into landlord_audit (id) values (?) on duplicate key update id = id'],
    'reflowed' => ["insert into landlord_audit (id) values (?)\n  ON\n  DUPLICATE /* x */ KEY UPDATE id = id"],
]);

it('reads a word as preceded by another only when it really is', function (): void {
    // The referential-action exception: `ON UPDATE` in a column definition is
    // not the statement updating anything.
    $referential = StatementText::of('create table landlord_audit (at timestamp on update current_timestamp)');
    $statement = StatementText::of('update landlord_audit set action = ?');

    expect($referential->containsWord('UPDATE', 'ON'))->toBeFalse()
        ->and($referential->containsWord('UPDATE'))->toBeTrue()
        ->and($statement->containsWord('UPDATE', 'ON'))->toBeTrue();
});

it('reads the identifier after a keyword, at depth zero only', function (string $sql, string $keyword, ?string $identifier): void {
    // What the tenant write gate asks (task T10) to decide whether an INSERT or
    // a DELETE inside the schema maintenance window names the migrator's own
    // table. A subquery's own FROM is at depth one and must not answer for the
    // statement.
    //
    // A schema qualifier is reported with the name (task T11): `migrations.x`
    // is `migrations.x` and not `migrations`, so a caller comparing against an
    // unqualified table name stops matching. Reporting the first identifier
    // only was the hole — an INSERT into `migrations.some_table` satisfied a
    // check meant for `migrations`.
    expect(StatementText::of($sql)->identifierAfter($keyword))->toBe($identifier);
})->with([
    'insert into a bare name' => ['insert into migrations (migration) values (?)', 'INTO', 'migrations'],
    'insert into a quoted name' => ['insert into `migrations` (`batch`) values (?)', 'INTO', 'migrations'],
    'insert mixed case' => ['INSERT INTO Migrations (migration) VALUES (?)', 'into', 'migrations'],
    'delete from' => ['delete from `migrations` where `migration` = ?', 'FROM', 'migrations'],
    'delete with a subquery' => [
        'delete from `migrations` where `batch` in (select max(`batch`) from `other`)',
        'FROM',
        'migrations',
    ],
    'insert selecting from elsewhere' => ['insert into `probe` select * from `migrations`', 'INTO', 'probe'],
    'keyword absent' => ['select 1', 'INTO', null],
    'nothing after the keyword' => ['delete from', 'FROM', null],
    'keyword only inside a subquery' => ['select (select 1 from `other`) as n', 'FROM', null],
    'qualified insert' => [
        'insert into migrations.probe (`marker`) values (?)',
        'INTO',
        'migrations.probe',
    ],
    'qualified insert, both halves quoted' => [
        'insert into `migrations`.`probe` (`marker`) values (?)',
        'INTO',
        'migrations.probe',
    ],
    'qualified insert, spaced around the dot' => [
        'insert into migrations . probe (`marker`) values (?)',
        'INTO',
        'migrations.probe',
    ],
    // One quoted identifier that happens to contain a dot, not a qualified
    // pair. It reports the same string, which is right for every caller there
    // is: a table called `migrations.probe` is not the migrator's own table
    // either.
    'one quoted identifier containing a dot' => [
        'insert into `migrations.probe` (`marker`) values (?)',
        'INTO',
        'migrations.probe',
    ],
    'qualified delete' => ['delete from migrations.probe where `marker` = ?', 'FROM', 'migrations.probe'],
    'qualified delete, both halves quoted' => [
        'delete from `migrations`.`probe` where `marker` = ?',
        'FROM',
        'migrations.probe',
    ],
    'qualifier is the schema, not the table' => [
        'insert into probe.migrations (`marker`) values (?)',
        'INTO',
        'probe.migrations',
    ],
    // A trailing dot keeps its dot, so it cannot be read as the bare name.
    'trailing dot' => ['insert into migrations.', 'INTO', 'migrations.'],
    'three parts' => ['delete from a.b.c where `marker` = ?', 'FROM', 'a.b.c'],
]);

it('reports everything said at depth zero before a keyword', function (string $sql, ?array $before): void {
    // What the tenant write gate asks (task T10) to tell MySQL's single-table
    // DELETE from its multi-table form, whose targets sit before FROM. Quoted
    // identifiers and literals are reported as well as bare words, so a target
    // smuggled in as `probe` cannot hide from a word-only reading.
    expect(StatementText::of($sql)->tokensBefore('FROM'))->toBe($before);
})->with([
    'plain delete' => ['delete from `migrations` where `migration` = ?', ['DELETE']],
    'with a modifier' => ['DELETE LOW_PRIORITY QUICK FROM `migrations`', ['DELETE', 'LOW_PRIORITY', 'QUICK']],
    'multi-table, bare target' => ['DELETE probe FROM migrations JOIN probe ON ?', ['DELETE', 'PROBE']],
    'multi-table, quoted target' => ['DELETE `probe` FROM migrations', ['DELETE', 'PROBE']],
    'multi-table, aliased' => ['DELETE p FROM migrations m JOIN probe p ON ?', ['DELETE', 'P']],
    // Punctuation is left out, so the `*` of a select list is not reported. A
    // comma in a DELETE target list is left out the same way, and the target
    // names either side of it are not.
    'select' => ['select * from `migrations`', ['SELECT']],
    'multi-table, two targets' => ['DELETE t1, t2 FROM migrations', ['DELETE', 'T1', 'T2']],
    'keyword only inside a subquery' => ['select (select ? from `other`) as n', null],
    'keyword absent' => ['delete `migrations`', null],
]);

it('finds a keyword at depth zero only', function (string $sql, string $word, bool $found): void {
    expect(StatementText::of($sql)->containsWordAtTopLevel($word))->toBe($found);
})->with([
    'join at depth zero' => ['DELETE FROM migrations USING migrations JOIN probe ON ?', 'JOIN', true],
    'using at depth zero' => ['DELETE FROM migrations USING probe', 'USING', true],
    'join inside a subquery' => [
        'delete from `migrations` where `batch` in (select `b` from `x` join `y` on ?)',
        'JOIN',
        false,
    ],
    'absent' => ['delete from `migrations` where `migration` = ?', 'JOIN', false],
    'inside a quoted identifier' => ['select `join` from `migrations`', 'JOIN', false],
]);

it('replaces every literal in the statement it hands back', function (): void {
    $sanitized = StatementText::of(
        "insert into landlord_audit (actor, note) values ('Sibongile Dlamini', 42)",
    )->sanitized();

    expect($sanitized)->not->toContain('Sibongile')
        ->and($sanitized)->not->toContain('42')
        ->and($sanitized)->toContain('?')
        ->and($sanitized)->toContain('landlord_audit');
});
