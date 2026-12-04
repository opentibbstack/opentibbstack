<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Contracts\ChecksSubdomain;
use OpenTibbStack\Core\Enums\SubdomainRefusal;
use OpenTibbStack\Core\Exceptions\SubdomainRefused;
use OpenTibbStack\Core\Tenancy\SubdomainRules;
use Tests\TestCase;

uses(TestCase::class);

/*
 * The subdomain format rules (Phase 1 deliverable 3, task T4).
 *
 * This file pins what a legal tenant subdomain looks like. Task T5 resolves on
 * it and task T6 creates on it, so a change here changes what every tenant URL
 * may look like.
 */

it('accepts a legal one-label subdomain', function (string $subdomain): void {
    expect((new SubdomainRules)->refusalFor($subdomain))->toBeNull();
})->with([
    'single letter' => 'a',
    'single digit' => '7',
    'a word' => 'demo',
    'hyphenated' => 'clinic-two',
    'letters and digits around a hyphen' => 'a1-b2',
    'all numeric' => '12345',
    'digit first' => '2nd-practice',
    'the longest label DNS allows' => [str_repeat('x', 63)],
]);

it('refuses an illegal subdomain and names the rule it broke', function (string $subdomain, SubdomainRefusal $refusal): void {
    expect((new SubdomainRules)->refusalFor($subdomain))->toBe($refusal);
})->with([
    'empty' => ['', SubdomainRefusal::Empty],

    'leading space' => [' demo', SubdomainRefusal::Whitespace],
    'trailing space' => ['demo ', SubdomainRefusal::Whitespace],
    'inner space' => ['de mo', SubdomainRefusal::Whitespace],
    'trailing newline' => ["demo\n", SubdomainRefusal::Whitespace],
    'leading tab' => ["\tdemo", SubdomainRefusal::Whitespace],
    'only whitespace' => ['   ', SubdomainRefusal::Whitespace],

    'one capital' => ['Demo', SubdomainRefusal::NotLowercase],
    'all capitals' => ['DEMO', SubdomainRefusal::NotLowercase],

    'underscore' => ['demo_1', SubdomainRefusal::IllegalCharacter],
    'a dot, so more than one label' => ['demo.clinic', SubdomainRefusal::IllegalCharacter],
    'a slash' => ['demo/x', SubdomainRefusal::IllegalCharacter],
    'an asterisk' => ['*', SubdomainRefusal::IllegalCharacter],
    'an accented letter' => ['démo', SubdomainRefusal::IllegalCharacter],
    'a null byte' => ["de\0mo", SubdomainRefusal::IllegalCharacter],
    'an IPv4 address' => ['127.0.0.1', SubdomainRefusal::IllegalCharacter],

    'one character past the DNS limit' => [str_repeat('x', 64), SubdomainRefusal::TooLong],

    'leading hyphen' => ['-demo', SubdomainRefusal::HyphenAtEdge],
    'trailing hyphen' => ['demo-', SubdomainRefusal::HyphenAtEdge],
    'a hyphen on its own' => ['-', SubdomainRefusal::HyphenAtEdge],

    'the punycode prefix' => ['xn--bcher-kva', SubdomainRefusal::PunycodeLabel],
    'the punycode prefix with one character after it' => ['xn--a', SubdomainRefusal::PunycodeLabel],

    'two hyphens in the middle' => ['de--mo', SubdomainRefusal::ConsecutiveHyphens],
    'a reserved-LDH prefix that is not punycode' => ['ab--cd', SubdomainRefusal::ConsecutiveHyphens],

    'a reserved name' => ['www', SubdomainRefusal::Reserved],
]);

it('refuses the whitespace before the reserved name, so nothing is trimmed on the way in', function (): void {
    // The rule order is part of the contract: a padded reserved name is
    // reported as whitespace, not as Reserved and not as NotLowercase.
    // Reporting Reserved here would mean the checker had trimmed and
    // lowercased the candidate before deciding, which would leave task T6
    // unable to say what it stored.
    $rules = new SubdomainRules;

    expect($rules->refusalFor(' WWW '))->toBe(SubdomainRefusal::Whitespace)
        ->and($rules->refusalFor('WWW'))->toBe(SubdomainRefusal::NotLowercase)
        ->and($rules->refusalFor('www'))->toBe(SubdomainRefusal::Reserved);
});

it('names the punycode prefix rather than the hyphen pair, though both apply', function (): void {
    // PunycodeLabel is checked first on purpose: "pick an ASCII name" is a
    // different conversation with an operator than "two hyphens in a row".
    expect((new SubdomainRules)->refusalFor('xn--bcher-kva'))->toBe(SubdomainRefusal::PunycodeLabel);
});

it('measures length in bytes, so a multi-byte name cannot buy extra characters', function (): void {
    // 32 two-byte characters is 64 bytes and 32 characters. It is refused for
    // its characters, not its length; the point is that the length rule never
    // sees a character count, because after the character-class rule the
    // string is ASCII and bytes and characters are the same number.
    expect((new SubdomainRules)->refusalFor(str_repeat('é', 32)))->toBe(SubdomainRefusal::IllegalCharacter);
});

it('accepts a legal name through assert() without throwing', function (): void {
    $rules = new SubdomainRules;

    $rules->assert('clinic-two');

    expect($rules->refusalFor('clinic-two'))->toBeNull();
});

it('throws from assert() carrying the refusal refusalFor() reports', function (string $subdomain, SubdomainRefusal $refusal): void {
    $rules = new SubdomainRules;

    try {
        $rules->assert($subdomain);
    } catch (SubdomainRefused $refused) {
        expect($refused->refusal)->toBe($refusal)
            ->and($refused->getMessage())->toBe($refusal->reason());

        return;
    }

    $this->fail('assert() accepted a subdomain that refusalFor() refuses.');
})->with([
    'reserved' => ['admin', SubdomainRefusal::Reserved],
    'empty' => ['', SubdomainRefusal::Empty],
    'punycode' => ['xn--a', SubdomainRefusal::PunycodeLabel],
    'padded' => [' admin', SubdomainRefusal::Whitespace],
]);

it('keeps the DNS limit and the tenants.subdomain column on the same number', function (): void {
    // The column is string('subdomain', 63) in the T3 migration, which is also
    // the longest a DNS label can be. The validator refuses 64 before MySQL
    // sees it, so neither side ever shortens a name.
    expect(SubdomainRules::MAX_LENGTH)->toBe(63);
});

it('is a final class reached through the contract', function (): void {
    // The rules are internal (decision 0014 section 3). Task T5 and task T6
    // resolve the contract, so neither can be handed a shorter list.
    $rules = new ReflectionClass(SubdomainRules::class);

    expect($rules->isFinal())->toBeTrue()
        ->and($rules->implementsInterface(ChecksSubdomain::class))->toBeTrue();
});

it('binds the checker as a singleton, on the contract alone', function (): void {
    expect(app()->bound(ChecksSubdomain::class))->toBeTrue()
        ->and(app(ChecksSubdomain::class))->toBeInstanceOf(SubdomainRules::class)
        ->and(app(ChecksSubdomain::class))->toBe(app(ChecksSubdomain::class));
});
