<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Identity\EmailAddress;

/*
 * The one normalisation an email address passes through (decision 0017,
 * Phase 2 task T1).
 *
 * Decision 0017 requires one function used by every lookup, and Phase 3 hashes
 * the normalised address: whatever this folds is what the keyed hash will fold,
 * and a disagreement between the two locks an existing account out silently.
 * This file is therefore the specification of the folding, written before
 * anything depends on it.
 *
 * No database and no application: the function decides from its argument, so
 * every case here is a string and an expectation. The addresses are all under
 * reserved example domains, which can never route anywhere.
 */

it('lowercases the address', function (): void {
    expect(EmailAddress::normalise('MAX@EXAMPLE.INVALID'))->toBe('max@example.invalid');
});

it('trims surrounding whitespace', function (string $given): void {
    // A pasted address arrives with whitespace often enough that the unique
    // index would otherwise hold two rows for one person.
    expect(EmailAddress::normalise($given))->toBe('max@example.invalid');
})->with([
    'leading space' => [' max@example.invalid'],
    'trailing space' => ['max@example.invalid '],
    'both' => ['  max@example.invalid  '],
    'a tab and a newline' => ["\tmax@example.invalid\n"],
]);

it('folds case and whitespace together', function (): void {
    expect(EmailAddress::normalise("  Max@Example.Invalid \n"))->toBe('max@example.invalid');
});

it('returns an already normalised address unchanged', function (): void {
    // Idempotence is what lets the Phase 3 backfill hash stored values and the
    // login path hash typed ones and get the same answer.
    $normalised = EmailAddress::normalise('max@example.invalid');

    expect(EmailAddress::normalise($normalised))->toBe($normalised);
});

it('keeps two addresses that differ beyond case distinct', function (string $left, string $right): void {
    // The line this file exists to hold. Dot folding and plus-tag stripping are
    // one provider's routing conventions, not properties of an address: RFC 5321
    // leaves the local part's meaning to the receiving host. Under a unique
    // index, folding them is not cosmetic — it is one person being refused an
    // account because another person's address folds onto theirs.
    expect(EmailAddress::normalise($left))->not->toBe(EmailAddress::normalise($right));
})->with([
    'a dot in the local part' => ['max.mustermann@example.invalid', 'maxmustermann@example.invalid'],
    'a plus tag' => ['max+practice@example.invalid', 'max@example.invalid'],
    'a different domain' => ['max@example.invalid', 'max@example.test'],
    'a different local part' => ['max@example.invalid', 'maxine@example.invalid'],
]);

it('folds case outside ASCII', function (): void {
    // mb_strtolower rather than strtolower: an internationalised domain or local
    // part must fold the same way the application will later hash it, and
    // strtolower() is locale-dependent and ASCII-only.
    expect(EmailAddress::normalise('MÜLLER@EXAMPLE.INVALID'))->toBe('müller@example.invalid');
});

it('leaves an empty string empty', function (): void {
    // Normalising is not validating. Whether an address is well formed is
    // decided by server-side input validation in the task that ships the first
    // write path (AGENTS.md rule 22), where a rejection has a request to be
    // reported against.
    expect(EmailAddress::normalise(''))->toBe('')
        ->and(EmailAddress::normalise('   '))->toBe('');
});
