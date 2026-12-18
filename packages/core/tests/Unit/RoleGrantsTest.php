<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Access\PermissionCatalogue;
use OpenTibbStack\Core\Access\RoleGrants;
use OpenTibbStack\Core\Exceptions\UnknownPermission;

/*
 * What a grant row is checked against, in both directions (Phase 2
 * deliverable 6, decision 0018, task T4).
 *
 * The decisions, with no database, no tenant and no application: a name the
 * installed code does not offer is refused on the way in and dropped on the way
 * out, and a dropped one is reported once rather than once per read.
 *
 * The registry here is the real `PermissionCatalogue`, so the four names core
 * offers are the four this file relies on. Nothing is stubbed: a stub would
 * prove the test's idea of the registry rather than the registry.
 */

/**
 * A `RoleGrants` and the reports it makes, so a test can assert on both.
 *
 * The collector is an `ArrayObject` rather than an array held by reference: the
 * reference would be lost the moment the pair below is returned as an array, and
 * the test would then assert on an empty copy and pass for the wrong reason.
 *
 * @return array{0: RoleGrants, 1: ArrayObject<int, array{0: string, 1: array<string, int|string|null>}>}
 */
function roleGrantsWithReports(): array
{
    /** @var ArrayObject<int, array{0: string, 1: array<string, int|string|null>}> $reports */
    $reports = new ArrayObject;

    $grants = new RoleGrants(
        new PermissionCatalogue,
        static function (string $message, array $context) use ($reports): void {
            $reports[] = [$message, $context];
        },
    );

    return [$grants, $reports];
}

it('accepts a permission the installed code offers', function (): void {
    [$grants] = roleGrantsWithReports();

    $grants->assertRegistered('core.roles.view');
})->throwsNoExceptions();

it('refuses a permission the installed code does not offer', function (string $name): void {
    [$grants] = roleGrantsWithReports();

    // Unregistered and malformed arrive the same way, because has() is false for
    // both and never throws: a grammar failure is not a different kind of
    // refusal from an absent name, it is the same denial.
    expect(fn () => $grants->assertRegistered($name))->toThrow(UnknownPermission::class);
})->with([
    'unregistered' => 'core.roles.invent',
    'another owner that is not installed' => 'patient-index.patients.export',
    'malformed: two segments' => 'core.roles',
    'malformed: uppercase' => 'CORE.ROLES.VIEW',
    'malformed: empty' => '',
    'malformed: whitespace' => 'core.roles. view',
]);

it('keeps only the stored names the registry still knows', function (): void {
    [$grants] = roleGrantsWithReports();

    expect($grants->filter(['core.roles.view', 'core.gone.away', 'core.memberships.manage'], 7))
        ->toBe(['core.roles.view', 'core.memberships.manage']);
});

it('reports a dead grant with the role id and the permission, and nothing else', function (): void {
    [$grants, $reports] = roleGrantsWithReports();

    $grants->filter(['core.gone.away'], 7);

    expect($reports)->toHaveCount(1)
        ->and($reports[0][1])->toBe([
            'role_id' => 7,
            'permission' => 'core.gone.away',
        ]);

    // The context keys are pinned above, which is the assertion that matters: a
    // role name is plain and may hold a person's name, so it never reaches a log
    // line (task T4, Max's rule). The message is a constant and carries no value
    // at all.
    expect($reports[0][0])->not->toContain('core.gone.away');
});

it('reports one dead grant once, however many times it is read', function (): void {
    [$grants, $reports] = roleGrantsWithReports();

    $grants->filter(['core.gone.away'], 7);
    $grants->filter(['core.gone.away'], 7);
    $grants->filter(['core.gone.away', 'core.roles.view'], 7);

    // Once per process per (role id, permission). A dead grant is a fact about
    // the installation, not about the request that noticed it, and one line per
    // role per request is how a real signal becomes noise nobody reads.
    expect($reports)->toHaveCount(1);
});

it('reports the same permission again for a different role, and a different permission again for the same role', function (): void {
    [$grants, $reports] = roleGrantsWithReports();

    $grants->filter(['core.gone.away'], 7);
    $grants->filter(['core.gone.away'], 8);
    $grants->filter(['core.also.gone'], 7);

    expect($reports)->toHaveCount(3)
        ->and(array_column(array_column($reports->getArrayCopy(), 1), 'role_id'))->toBe([7, 8, 7]);
});

it('reports an arbitrary stored name sanitised', function (): void {
    [$grants, $reports] = roleGrantsWithReports();

    // A grant row can be written by hand, so a stored name can be arbitrary
    // bytes, and the report goes to a log file. It gets the same treatment
    // UnknownPermission gives an untrusted name: one question mark per byte
    // outside the grammar's own alphabet.
    $grants->filter(["core.roles.view\x00; drop"], 7);

    expect($reports)->toHaveCount(1)
        ->and($reports[0][1]['permission'])->toBe('core.roles.view???drop');
});

it('reports nothing when every stored name is offered', function (): void {
    [$grants, $reports] = roleGrantsWithReports();

    expect($grants->filter(['core.roles.view', 'core.roles.manage'], 7))
        ->toBe(['core.roles.view', 'core.roles.manage'])
        ->and($reports->getArrayCopy())->toBe([]);
});

it('returns an empty set for a role with no grants', function (): void {
    [$grants, $reports] = roleGrantsWithReports();

    // The state every role is in today: nothing grants anything until task T5
    // seeds the built-in roles, and a role that holds nothing denies everybody.
    expect($grants->filter([], 7))->toBe([])
        ->and($reports->getArrayCopy())->toBe([]);
});
