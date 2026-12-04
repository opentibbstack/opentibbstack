<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Enums\StatementVerb;

/*
 * The statement verbs the policy reads (AGENTS.md rule 20, task T-A1).
 *
 * The backed values are SQL keywords, and they are matched against statement
 * text, so the casing and the spelling are the contract.
 */

it('names each verb with its SQL keyword', function (): void {
    $values = array_map(static fn (StatementVerb $verb): string => $verb->value, StatementVerb::cases());

    expect($values)->toBe([
        'SELECT',
        'INSERT',
        'UPDATE',
        'DELETE',
        'REPLACE',
        'TRUNCATE',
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
        'OTHER',
    ]);
});

it('reads a keyword whatever its casing', function (string $keyword): void {
    expect(StatementVerb::fromKeyword($keyword))->toBe(StatementVerb::Delete);
})->with(['delete', 'DELETE', 'Delete', 'dElEtE']);

it('reads an unknown keyword as Other rather than failing', function (string $keyword): void {
    // The policy has to reach a decision about every statement, so a verb it
    // cannot name has to be a verb, not an exception. Other is on no
    // allow-list, so it is refused on a protected table.
    expect(StatementVerb::fromKeyword($keyword))->toBe(StatementVerb::Other);
})->with(['set', 'show', 'begin', 'analyze', '']);
