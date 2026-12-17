<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Contracts\Permission;

/*
 * The permission value object itself (Phase 2 deliverable 9, task T3): what it
 * carries, what it derives and what it deliberately does not hold.
 */

it('derives the owner from the first segment', function (string $name, string $owner): void {
    expect(Permission::named($name, 'A description.')->owner())->toBe($owner);
})->with([
    'core' => ['core.roles.view', 'core'],
    'a module' => ['patient-index.patients.export', 'patient-index'],
    'one letter' => ['a.b.c', 'a'],
]);

it('derives the group from the first two segments', function (string $name, string $group): void {
    expect(Permission::named($name, 'A description.')->group())->toBe($group);
})->with([
    'core roles' => ['core.roles.view', 'core.roles'],
    'core memberships' => ['core.memberships.manage', 'core.memberships'],
    'a module' => ['patient-index.patients.export', 'patient-index.patients'],
]);

it('puts the view and manage halves of one subject in one group', function (): void {
    // What the role screen groups on, and the reason the group is derived
    // rather than declared: these two cannot disagree about where they belong.
    expect(Permission::named('core.roles.view', 'A description.')->group())
        ->toBe(Permission::named('core.roles.manage', 'A description.')->group());
});

it('keeps the description it was given', function (): void {
    $permission = Permission::named('core.roles.view', 'See this practice\'s roles.');

    expect($permission->description)->toBe('See this practice\'s roles.')
        ->and($permission->name)->toBe('core.roles.view');
});

it('refuses a description that is missing or more than one line', function (string $description): void {
    expect(fn (): Permission => Permission::named('core.roles.view', $description))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'empty' => '',
    'whitespace only' => '   ',
    'a newline' => "See this practice's roles.\nAnd its permissions.",
    'a carriage return' => "See this practice's roles.\r",
]);

it('is a final readonly value object that cannot be constructed directly', function (): void {
    $permission = new ReflectionClass(Permission::class);

    expect($permission->isFinal())->toBeTrue()
        ->and($permission->isReadOnly())->toBeTrue()
        ->and($permission->getConstructor()?->isPrivate())->toBeTrue();
});

it('carries a name and a description, and nothing else', function (): void {
    // Phase 2 deliverable 13's re-authentication marker and Phase 4
    // deliverable 8's field-level marker are later tasks. Either is added as an
    // optional promoted parameter without breaking a caller, and this assertion
    // is what makes adding one a deliberate change.
    $properties = array_map(
        static fn (ReflectionProperty $property): string => $property->getName(),
        (new ReflectionClass(Permission::class))->getProperties(),
    );

    expect($properties)->toBe(['name', 'description']);
});

it('pins the lengths the grammar and the future grant column share', function (): void {
    expect(Permission::MAX_LENGTH)->toBe(120)
        ->and(Permission::MAX_SEGMENT_LENGTH)->toBe(40)
        ->and(Permission::SEGMENTS)->toBe(3)
        // Three maximum-length segments and two dots is 122, so the whole-name
        // cap is the binding one. A change that made the segment cap binding
        // instead would be a silent widening of what a name may hold.
        ->and(Permission::SEGMENTS * Permission::MAX_SEGMENT_LENGTH + (Permission::SEGMENTS - 1))
        ->toBeGreaterThan(Permission::MAX_LENGTH);
});
