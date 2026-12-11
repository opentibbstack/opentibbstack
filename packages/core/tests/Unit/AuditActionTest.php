<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Audit\AuditAction;

/*
 * The shape of an audit action name (task T-A2).
 *
 * An action name is what the audit viewer filters on and what the indexed
 * `action` column holds, so it is validated rather than trusted. The list of
 * names is deliberately open: see AuditAction for why this is not an enum.
 */

it('accepts a dotted lowercase name', function (string $action): void {
    expect(AuditAction::of($action)->value)->toBe($action);
})->with([
    'tenant.created',
    'tenant.state_changed',
    'landlord.migrated',
    'tenant.database.created',
    'user.role2.assigned',
]);

it('refuses a name that is not a name', function (string $action): void {
    expect(fn () => AuditAction::of($action))->toThrow(InvalidArgumentException::class);
})->with([
    'an empty name' => [''],
    'one segment' => ['created'],
    'uppercase' => ['Tenant.Created'],
    'a space' => ['tenant created'],
    'punctuation' => ['tenant.created!'],
    'a leading dot' => ['.created'],
    'a trailing dot' => ['tenant.'],
    'two dots' => ['tenant..created'],
    'a leading digit in a segment' => ['tenant.2created'],
    'a hyphen' => ['tenant-state.changed'],
    // `$` matches immediately before a final newline as well as at the end of
    // the subject, so a pattern anchored with `$` and no `D` modifier accepts a
    // valid name with one appended (task T12b).
    'a trailing newline' => ["tenant.created\n"],
]);

it('refuses a name longer than the column', function (): void {
    $action = 'tenant.'.str_repeat('a', AuditAction::MAX_LENGTH);

    expect(fn () => AuditAction::of($action))->toThrow(InvalidArgumentException::class);
});

it('accepts a name exactly as long as the column', function (): void {
    $action = 'tenant.'.str_repeat('a', AuditAction::MAX_LENGTH - 7);

    expect(AuditAction::of($action)->value)->toHaveLength(AuditAction::MAX_LENGTH);
});
