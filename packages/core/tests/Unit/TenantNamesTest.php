<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Tenancy\TenantNames;

/*
 * What a tenant's database and MySQL account are called (Phase 1 deliverable 4,
 * task T6).
 *
 * No database and no application: the convention is a decision about strings,
 * and it is testable as one. CreateTenantTest in the skeleton is what proves
 * the names reach MySQL.
 */

it('names a tenant database and account after the tenant id', function (): void {
    $names = TenantNames::forEnvironment('production', null);

    expect($names->database(5))->toBe('ots_t_5')
        ->and($names->account(5))->toBe('ots_t_5')
        ->and($names->suffix)->toBe('');
});

it('appends the suffix in the testing environment', function (): void {
    $names = TenantNames::forEnvironment('testing', '_testing');

    expect($names->database(7))->toBe('ots_t_7_testing')
        ->and($names->account(7))->toBe('ots_t_7_testing');
});

it('ignores the suffix in every other environment', function (string $environment): void {
    $names = TenantNames::forEnvironment($environment, '_testing');

    // A developer who exports the variable in a shell and then runs the command
    // against a real platform gets production names, not a refusal and not a
    // suffixed database.
    expect($names->database(9))->toBe('ots_t_9')
        ->and($names->suffix)->toBe('');
})->with(['production', 'local', 'staging']);

it('refuses a testing suffix that is not usable', function (mixed $suffix): void {
    expect(fn (): TenantNames => TenantNames::forEnvironment('testing', $suffix))
        ->toThrow(RuntimeException::class);
})->with([
    'uppercase' => ['_TESTING'],
    'no leading underscore' => ['testing'],
    'not ending in _testing' => ['_scratch'],
    'not a string' => [7],
    'hyphenated' => ['_test-ing'],
]);

it('treats an unset suffix as no suffix, even in testing', function (): void {
    expect(TenantNames::forEnvironment('testing', null)->suffix)->toBe('')
        ->and(TenantNames::forEnvironment('testing', '')->suffix)->toBe('');
});

it('refuses an id that cannot name anything', function (int $id): void {
    $names = TenantNames::forEnvironment('production', null);

    expect(fn (): string => $names->database($id))->toThrow(RuntimeException::class, 'positive integer')
        ->and(fn (): string => $names->account($id))->toThrow(RuntimeException::class, 'positive integer');
})->with([0, -1]);

it('refuses an account name that would not fit MySQL', function (): void {
    $names = TenantNames::forEnvironment('testing', '_testing');

    // 'ots_t_' plus '_testing' is 14 characters, so 19 digits of id is past
    // MySQL's 32-character account limit while still inside the 64-character
    // database limit.
    $id = 9_223_372_036_854_775_807;

    expect($names->database($id))->toBe('ots_t_'.$id.'_testing')
        ->and(fn (): string => $names->account($id))->toThrow(RuntimeException::class, 'MySQL allows 32');
});

it('recognises the names it produces and nothing else', function (): void {
    $names = TenantNames::forEnvironment('testing', '_testing');

    expect($names->matches('ots_t_42_testing'))->toBeTrue()
        ->and($names->matches('ots_t_42'))->toBeFalse()
        ->and($names->matches('ots_t_0_testing'))->toBeFalse()
        ->and($names->matches('ots_t__testing'))->toBeFalse()
        ->and($names->matches('ots_tenant_a_testing'))->toBeFalse()
        ->and($names->matches('ots_t_42_testing_extra'))->toBeFalse();
});

it('makes a unique placeholder for the columns that cannot be named yet', function (): void {
    $first = TenantNames::placeholder();
    $second = TenantNames::placeholder();

    expect($first)->toStartWith(TenantNames::PLACEHOLDER_PREFIX)
        ->and($first)->not->toBe($second)
        ->and(strlen($first))->toBeLessThanOrEqual(TenantNames::MAX_ACCOUNT_LENGTH)
        ->and($first)->toMatch('/\A[a-z0-9_]+\z/');
});

it('normalises a subdomain by trimming and lowercasing it, and nothing else', function (): void {
    expect(TenantNames::normaliseSubdomain('  DEMO  '))->toBe('demo')
        ->and(TenantNames::normaliseSubdomain("\tNorthSide\n"))->toBe('northside')
        // Nothing is repaired: an illegal character stays, for ChecksSubdomain
        // to refuse by name.
        ->and(TenantNames::normaliseSubdomain('a b'))->toBe('a b')
        ->and(TenantNames::normaliseSubdomain('demo--clinic'))->toBe('demo--clinic');
});
