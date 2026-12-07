<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Database\TenantDatabaseCredential;
use OpenTibbStack\Core\Enums\TenantCreationStep;
use OpenTibbStack\Core\Exceptions\TenantCreationFailed;

/*
 * What a failed creation says, and what it refuses to say (Phase 1 deliverable
 * 4, task T6).
 *
 * The message is the operator's instruction, so it has to name the step, the
 * tenant and whether the subdomain can be reused. It must never name the
 * practice (decision 0015) or a credential (AGENTS.md rule 12).
 */

it('names the step, the tenant and what the rollback removed', function (): void {
    $failure = TenantCreationFailed::atStep(TenantCreationStep::Grants, 42, ['account']);

    expect($failure->step)->toBe(TenantCreationStep::Grants)
        ->and($failure->tenantId)->toBe(42)
        ->and($failure->cleaned)->toBe(['account'])
        ->and($failure->getMessage())->toContain('tenant [42]')
        ->and($failure->getMessage())->toContain('at the [grants] step')
        ->and($failure->getMessage())->toContain('[account]')
        ->and($failure->getMessage())->toContain('stays suspended');
});

it('says so when the rollback removed nothing', function (): void {
    expect(TenantCreationFailed::atStep(TenantCreationStep::Database, 7, [])->getMessage())
        ->toContain('nothing was removed by the rollback');
});

it('tells the operator to choose another subdomain once the row exists', function (TenantCreationStep $step): void {
    expect(TenantCreationFailed::atStep($step, 7, [])->getMessage())
        ->toContain('choose a different subdomain');
})->with([
    [TenantCreationStep::Database],
    [TenantCreationStep::Account],
    [TenantCreationStep::Grants],
    [TenantCreationStep::Migrations],
    [TenantCreationStep::Activation],
]);

it('says the subdomain is free when the insert itself rolled back', function (): void {
    $failure = TenantCreationFailed::atRowInsert('that subdomain is already taken');

    expect($failure->step)->toBe(TenantCreationStep::Row)
        ->and($failure->tenantId)->toBeNull()
        ->and($failure->cleaned)->toBe([])
        ->and($failure->getMessage())->toContain('already taken')
        ->and($failure->getMessage())->toContain('no database, MySQL account or subdomain was consumed');
});

it('reports the length of an unstorable name and never the name', function (): void {
    $message = TenantCreationFailed::nameNotStorable(240, 190)->getMessage();

    expect($message)->toContain('240')
        ->and($message)->toContain('190')
        ->and($message)->toContain('decision 0015');
});

it('carries the cause without carrying its message', function (): void {
    $cause = new RuntimeException('MySQL said something with a credential in it');

    $failure = TenantCreationFailed::atStep(TenantCreationStep::Account, 3, [], $cause);

    expect($failure->getPrevious())->toBe($cause)
        ->and($failure->getMessage())->not->toContain('credential in it');
});

it('generates a password that is safe to interpolate and unique per call', function (): void {
    $first = TenantDatabaseCredential::generate();
    $second = TenantDatabaseCredential::generate();

    expect($first->reveal())->toMatch(TenantDatabaseCredential::PATTERN)
        ->and($first->reveal())->not->toBe($second->reveal())
        ->and(strlen($first->reveal()))->toBe(TenantDatabaseCredential::BYTES * 2);

    // The hexadecimal alphabet is what makes the one statement that cannot bind
    // this value safe by construction.
    $first->assertSafeToInterpolate();

    expect($first->reveal())->not->toContain("'")
        ->and($first->reveal())->not->toContain('\\');
});

it('is not stringable, so it cannot be interpolated by accident', function (): void {
    expect(method_exists(TenantDatabaseCredential::class, '__toString'))->toBeFalse();
});

it('knows which steps spend the subdomain', function (): void {
    expect(TenantCreationStep::Row->spendsTheSubdomain())->toBeFalse()
        ->and(TenantCreationStep::Database->spendsTheSubdomain())->toBeTrue()
        ->and(TenantCreationStep::Activation->spendsTheSubdomain())->toBeTrue();
});
