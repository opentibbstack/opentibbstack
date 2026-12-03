<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Enums\TenantState;

/*
 * The tenant lifecycle states (decision 0008).
 *
 * The backed values sit in the `state` column of the landlord `tenants` table,
 * so this file pins the vocabulary: renaming a value is a data migration and a
 * proposal, and both start with a failure here.
 */

it('has exactly the four states decision 0008 names', function (): void {
    $values = array_map(static fn (TenantState $state): string => $state->value, TenantState::cases());

    expect($values)->toBe(['active', 'read-only', 'suspended', 'exited']);
});

it('reads each state back from its stored value', function (string $value): void {
    expect(TenantState::from($value)->value)->toBe($value);
})->with(['active', 'read-only', 'suspended', 'exited']);

it('has no state for deletion', function (): void {
    // Decision 0008: data is kept in every state, deletion is a manual
    // two-person step after export, and there is no crypto-shredding. A state
    // that implied deletion would invite a code path that deletes.
    $values = array_map(static fn (TenantState $state): string => $state->value, TenantState::cases());

    expect($values)->not->toContain('deleted');
});

it('carries no behaviour of its own', function (): void {
    // What a state permits is enforced on the server in one place per write
    // path: task T10 for requests and models, task T11 for the state commands.
    // A helper here would invite a caller to decide locally instead, which is
    // how a write path ends up checked in the UI only.
    $declared = array_values(array_map(
        static fn (ReflectionMethod $method): string => $method->getName(),
        array_filter(
            (new ReflectionClass(TenantState::class))->getMethods(),
            static fn (ReflectionMethod $method): bool => $method->getDeclaringClass()->getName() === TenantState::class,
        ),
    ));

    // cases(), from() and tryFrom() come with every backed enum.
    expect(array_diff($declared, ['cases', 'from', 'tryFrom']))->toBe([]);
});
