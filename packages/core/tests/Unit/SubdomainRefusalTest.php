<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Enums\SubdomainRefusal;

/*
 * The refusal reasons (Phase 1 deliverable 3, task T4).
 *
 * The backed values are what a console command, a log line and a test assert
 * on, so renaming one is a change to published surface (decision 0014 section
 * 2) and starts with a failure here.
 */

it('has exactly the nine refusals the rules can report, in rule order', function (): void {
    $values = array_map(static fn (SubdomainRefusal $case): string => $case->value, SubdomainRefusal::cases());

    expect($values)->toBe([
        'empty',
        'whitespace',
        'not-lowercase',
        'illegal-character',
        'too-long',
        'hyphen-at-edge',
        'punycode-label',
        'consecutive-hyphens',
        'reserved',
    ]);
});

it('reads each refusal back from its stored value', function (string $value): void {
    expect(SubdomainRefusal::from($value)->value)->toBe($value);
})->with([
    'empty',
    'whitespace',
    'not-lowercase',
    'illegal-character',
    'too-long',
    'hyphen-at-edge',
    'punycode-label',
    'consecutive-hyphens',
    'reserved',
]);

it('gives every refusal a finished sentence', function (): void {
    // reason() is the only place refusal wording lives, so the neutral
    // not-found page (task T5) and the creation command (task T6) explain the
    // same rule in the same words. A new case with no arm fails here, because
    // match() over cases() throws rather than returning a default.
    foreach (SubdomainRefusal::cases() as $case) {
        $reason = $case->reason();

        expect($reason)->not->toBe('')
            ->and($reason)->toEndWith('.')
            ->and($reason)->not->toContain('%s')
            ->and($reason)->not->toContain('{')
            ->and($reason)->not->toContain('}');
    }
});

it('never puts the candidate in a reason', function (): void {
    // A reason reaches logs, error pages and bug reports (AGENTS.md rule 11).
    // The candidate is untrusted input, so no reason can be built from it:
    // reason() takes no argument, which is the structural half of that
    // promise, and the sanitised candidate lives on the exception instead.
    $reason = new ReflectionMethod(SubdomainRefusal::class, 'reason');

    expect($reason->getNumberOfParameters())->toBe(0)
        ->and($reason->getReturnType()?->__toString())->toBe('string');
});
