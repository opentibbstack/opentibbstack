<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Tenancy\TenantStateTransitions;
use OpenTibbStack\Core\Tenancy\TenantWorkStates;

/*
 * Which state a tenant may move to, and when that move needs the schema first
 * (decision 0008, task T11).
 *
 * The class is the one place either question is answered, so this is the one
 * place either answer is pinned. The three moves decision 0008 names are pinned
 * by name, separately from the three that are a task T11 build choice, so a
 * reader of this file can see which is which without opening the decision.
 */

it('makes the three moves decision 0008 names', function (TenantState $from, TenantState $to): void {
    expect(TenantStateTransitions::permits($from, $to))->toBeTrue();
})->with([
    // Non-payment: read-only first, then suspended.
    'active to read-only' => [TenantState::Active, TenantState::ReadOnly],
    'read-only to suspended' => [TenantState::ReadOnly, TenantState::Suspended],
    // Exit: lock the tenant read-only, then hand over the archive.
    'read-only to exited' => [TenantState::ReadOnly, TenantState::Exited],
]);

it('makes the three moves back that are a task T11 build choice', function (TenantState $from, TenantState $to): void {
    // Decision 0008 describes no way back. These are recorded in
    // TenantStateTransitions and skeleton/README.md, and a MASTERPLAN open item
    // hands ratification to Max before the Phase 5 platform-admin screens.
    expect(TenantStateTransitions::permits($from, $to))->toBeTrue();
})->with([
    'read-only to active' => [TenantState::ReadOnly, TenantState::Active],
    'suspended to read-only' => [TenantState::Suspended, TenantState::ReadOnly],
    'suspended to active' => [TenantState::Suspended, TenantState::Active],
]);

it('refuses a move that would skip read-only on the way down', function (TenantState $to): void {
    // The set fixes the order the states are passed through: suspended and
    // exited are reached from read-only and from nowhere else. It does not stop
    // an operator running two commands in a row, and does not claim to.
    expect(TenantStateTransitions::permits(TenantState::Active, $to))->toBeFalse();
})->with([
    'active to suspended' => [TenantState::Suspended],
    'active to exited' => [TenantState::Exited],
]);

it('refuses every move out of exited', function (TenantState $to): void {
    // Decision 0008 gives an exited practice no access except the platform
    // admin's exit tools and describes no re-entry, so this fails closed.
    // Exited to exited is not here: it is the same state, which is not a move
    // at all.
    expect(TenantStateTransitions::permits(TenantState::Exited, $to))->toBeFalse();
})->with([
    'to active' => [TenantState::Active],
    'to read-only' => [TenantState::ReadOnly],
    'to suspended' => [TenantState::Suspended],
]);

it('leaves exited with no targets', function (): void {
    expect(TenantStateTransitions::targetsFrom(TenantState::Exited))->toBe([]);
});

it('never reports a state as a move to itself', function (TenantState $state): void {
    // Asking for the state a tenant is already in is not a transition, and
    // ChangeTenantState answers it before it asks this class anything.
    expect(TenantStateTransitions::targetsFrom($state))->not->toContain($state)
        ->and(TenantStateTransitions::permits($state, $state))->toBeFalse();
})->with([
    'active' => [TenantState::Active],
    'read-only' => [TenantState::ReadOnly],
    'suspended' => [TenantState::Suspended],
    'exited' => [TenantState::Exited],
]);

it('classifies every ordered pair of states exactly once', function (): void {
    // Three classes, in precedence order: the same state is not a move, then a
    // permitted move, then a refused one. Every ordered pair falls in exactly
    // one, and the totals are pinned so that adding a move cannot quietly
    // change the shape of the table.
    //
    // A fifth state added to the enum fails here too: targetsFrom() is a match
    // on the enum, and PHP's match throws on an unhandled case.
    $same = 0;
    $permitted = 0;
    $refused = 0;

    foreach (TenantState::cases() as $from) {
        foreach (TenantState::cases() as $to) {
            $classes = [
                $from === $to,
                $from !== $to && TenantStateTransitions::permits($from, $to),
                $from !== $to && ! TenantStateTransitions::permits($from, $to),
            ];

            expect(array_filter($classes))->toHaveCount(1);

            $same += $classes[0] ? 1 : 0;
            $permitted += $classes[1] ? 1 : 0;
            $refused += $classes[2] ? 1 : 0;
        }
    }

    expect(TenantState::cases())->toHaveCount(4)
        ->and($same)->toBe(4)
        ->and($permitted)->toBe(6)
        // active to suspended, active to exited, suspended to exited, and the
        // three moves out of exited.
        ->and($refused)->toBe(6)
        ->and($same + $permitted + $refused)->toBe(16);
});

it('needs the schema only when a tenant leaves a state that admits no work for one that does', function (
    TenantState $from,
    TenantState $to,
    bool $needed,
): void {
    expect(TenantStateTransitions::requiresSchemaUpToDate($from, $to))->toBe($needed);
})->with([
    // The resume moves. ots:migrate-tenants does not cover these tenants by
    // default, so they can be behind on schema.
    'suspended to read-only' => [TenantState::Suspended, TenantState::ReadOnly, true],
    'suspended to active' => [TenantState::Suspended, TenantState::Active, true],
    // Both tenants are already serving requests and already covered by
    // ots:migrate-tenants. Running DDL on a live practice's database as a side
    // effect of restricting its writes is not something an operator asked for.
    'active to read-only' => [TenantState::Active, TenantState::ReadOnly, false],
    'read-only to active' => [TenantState::ReadOnly, TenantState::Active, false],
    // Going down: nothing will be admitted afterwards, so there is no schema to
    // be current for.
    'read-only to suspended' => [TenantState::ReadOnly, TenantState::Suspended, false],
    'read-only to exited' => [TenantState::ReadOnly, TenantState::Exited, false],
]);

it('derives the schema rule from TenantWorkStates rather than listing states', function (): void {
    // The predicate is one statement read twice, so a fifth state classified in
    // TenantWorkStates is classified here with it and nowhere else.
    foreach (TenantState::cases() as $from) {
        foreach (TenantState::cases() as $to) {
            $expected = ! TenantWorkStates::permitsBackgroundWork($from)
                && TenantWorkStates::permitsBackgroundWork($to);

            expect(TenantStateTransitions::requiresSchemaUpToDate($from, $to))->toBe($expected);
        }
    }
});

it('needs the schema for no move into a state that admits no work', function (): void {
    // The direction that matters for safety: a move that migrates is always a
    // move into a state that serves requests or runs work, so the migration is
    // never the last thing to happen to a tenant nobody can reach.
    foreach (TenantState::cases() as $from) {
        foreach (TenantState::cases() as $to) {
            if (! TenantStateTransitions::requiresSchemaUpToDate($from, $to)) {
                continue;
            }

            expect(TenantWorkStates::permitsBackgroundWork($to))->toBeTrue()
                ->and(TenantWorkStates::permitsBackgroundWork($from))->toBeFalse();
        }
    }
});
