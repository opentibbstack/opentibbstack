<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Access\CorePermissions;
use OpenTibbStack\Core\Contracts\Permission;

/*
 * The four permissions core offers (Phase 2 deliverable 9, task T3).
 *
 * The exact list is pinned, approved by Max as part of this task, so that a
 * fifth permission is a visible diff rather than a quiet widening. Every later
 * name — core.identities.*, core.impersonation.start, core.audit.view,
 * core.settings.manage — needs Max's approval in the task that ships its
 * surface.
 */

it('declares exactly the four permissions Phase 2 approved', function (): void {
    $names = array_map(
        static fn (Permission $permission): string => $permission->name,
        (new CorePermissions)->permissions(),
    );

    expect($names)->toBe([
        'core.roles.view',
        'core.roles.manage',
        'core.memberships.view',
        'core.memberships.manage',
    ]);
});

it('owns the reserved framework owner', function (): void {
    expect((new CorePermissions)->owner())->toBe('core')
        ->and(CorePermissions::OWNER)->toBe('core');
});

it('declares every permission under its own owner', function (): void {
    foreach ((new CorePermissions)->permissions() as $permission) {
        expect($permission->owner())->toBe(CorePermissions::OWNER)
            ->and($permission->name)->toStartWith('core.');
    }
});

it('names no permission twice', function (): void {
    $names = array_map(
        static fn (Permission $permission): string => $permission->name,
        (new CorePermissions)->permissions(),
    );

    expect(array_values(array_unique($names)))->toBe($names);
});

it('gives every permission a one-line description', function (): void {
    foreach ((new CorePermissions)->permissions() as $permission) {
        expect(trim($permission->description))->not->toBeEmpty()
            ->and($permission->description)->toEndWith('.')
            ->and($permission->description)->not->toContain("\n")
            ->and($permission->description)->not->toContain("\r");
    }
});

it('splits each subject into a view half and a manage half', function (): void {
    // Deny by default (deliverable 10) only means something if reading and
    // changing are separately grantable: a role that may see who has access is
    // not thereby a role that may hand access out.
    $groups = [];

    foreach ((new CorePermissions)->permissions() as $permission) {
        $groups[$permission->group()][] = $permission->name;
    }

    expect($groups)->toBe([
        'core.roles' => ['core.roles.view', 'core.roles.manage'],
        'core.memberships' => ['core.memberships.view', 'core.memberships.manage'],
    ]);
});

it('does not declare a permission a later task has to approve', function (string $name): void {
    $names = array_map(
        static fn (Permission $permission): string => $permission->name,
        (new CorePermissions)->permissions(),
    );

    expect($names)->not->toContain($name);
})->with([
    'the central identity screens, task T9' => 'core.identities.view',
    'identity management, task T9' => 'core.identities.manage',
    'impersonation, deliverable 12 and task T16' => 'core.impersonation.start',
    'the audit viewer, Phase 4 deliverable 7' => 'core.audit.view',
    'tenant settings, Phase 5 deliverable 6' => 'core.settings.manage',
]);
