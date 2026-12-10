<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Tenancy\TenantWorkStates;

/*
 * What each tenant state permits (decision 0008, tasks T9 and T10).
 *
 * The class is the one place either question is answered, so this is the one
 * place either answer is pinned. `skeleton/tests/Feature/TenantSelectionTest.php`
 * pins the other half of the first question: that the scheduled selector and the
 * queue gate take the same answer.
 */

it('permits background work for active and read-only only', function (TenantState $state, bool $permitted): void {
    expect(TenantWorkStates::permitsBackgroundWork($state))->toBe($permitted);
})->with([
    'active' => [TenantState::Active, true],
    // A practice that can still read its records needs the work that keeps them
    // readable to keep running; the write that work attempts is what the write
    // gate refuses.
    'read-only' => [TenantState::ReadOnly, true],
    // A notice page with no background jobs — and what a tenant being created
    // right now looks like.
    'suspended' => [TenantState::Suspended, false],
    'exited' => [TenantState::Exited, false],
]);

it('permits a write for active only', function (TenantState $state, bool $permitted): void {
    expect(TenantWorkStates::permitsWrites($state))->toBe($permitted);
})->with([
    'active' => [TenantState::Active, true],
    'read-only' => [TenantState::ReadOnly, false],
    'suspended' => [TenantState::Suspended, false],
    'exited' => [TenantState::Exited, false],
]);

it('lists the states it permits, derived rather than written out twice', function (): void {
    expect(TenantWorkStates::permitted())->toBe([TenantState::Active, TenantState::ReadOnly])
        ->and(TenantWorkStates::writable())->toBe([TenantState::Active]);
});

it('classifies every state the enum declares, both ways', function (): void {
    // A fifth state added to the enum has to be classified in both matches
    // before either answer means anything: PHP's match throws on an unhandled
    // case, so this fails loudly rather than silently permitting or refusing.
    foreach (TenantState::cases() as $state) {
        expect(TenantWorkStates::permitsBackgroundWork($state))->toBeBool()
            ->and(TenantWorkStates::permitsWrites($state))->toBeBool();
    }

    expect(TenantState::cases())->toHaveCount(4);
});

it('never permits a write in a state that refuses background work', function (): void {
    // The two questions differ in one direction only: read-only permits work and
    // refuses writes. A state that refused work while permitting writes would be
    // a practice nothing maintains and anything can change.
    $writableButIdle = array_values(array_filter(
        TenantWorkStates::writable(),
        static fn (TenantState $state): bool => ! TenantWorkStates::permitsBackgroundWork($state),
    ));

    expect($writableButIdle)->toBe([]);
});
