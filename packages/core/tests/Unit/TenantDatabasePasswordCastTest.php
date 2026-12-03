<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Support\Facades\Crypt;
use OpenTibbStack\Core\Casts\TenantDatabasePassword;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Tests\TestCase;

/*
 * The cast on its own, with no database (Phase 1 task T3).
 *
 * The round trip through a saved row is proved in
 * skeleton/tests/Feature/TenantModelTest.php. What is proved here is the
 * behaviour at the edges: an unreadable value fails closed, and no failure
 * message carries the password or the ciphertext (AGENTS.md rules 11 and 12).
 */

uses(TestCase::class);

const CAST_PASSWORD = 'tenant-db-password-7f2b40';

function passwordCast(): TenantDatabasePassword
{
    return new TenantDatabasePassword;
}

it('encrypts on the way in and decrypts on the way out', function (): void {
    $stored = passwordCast()->set(new Tenant, 'db_password', CAST_PASSWORD, []);

    expect($stored)->toHaveKey('db_password');

    $ciphertext = $stored['db_password'];

    expect($ciphertext)->toBeString()
        ->and($ciphertext)->not->toBe(CAST_PASSWORD)
        ->and($ciphertext)->not->toContain(CAST_PASSWORD)
        ->and(passwordCast()->get(new Tenant, 'db_password', $ciphertext, []))->toBe(CAST_PASSWORD);
});

it('produces different ciphertext every time', function (): void {
    $first = passwordCast()->set(new Tenant, 'db_password', CAST_PASSWORD, [])['db_password'];
    $second = passwordCast()->set(new Tenant, 'db_password', CAST_PASSWORD, [])['db_password'];

    expect($first)->not->toBe($second);
});

it('passes null through in both directions', function (): void {
    // The column is NOT NULL, so null means a model that has not been filled
    // yet. Refusing it would make every attribute read on a fresh model throw.
    expect(passwordCast()->set(new Tenant, 'db_password', null, []))->toBe(['db_password' => null])
        ->and(passwordCast()->get(new Tenant, 'db_password', null, []))->toBeNull()
        ->and(passwordCast()->get(new Tenant, 'db_password', '', []))->toBeNull();
});

it('refuses an empty password', function (): void {
    // A tenant MySQL user with no password is reachable by anyone allowed to
    // connect from that host.
    expect(fn () => passwordCast()->set(new Tenant, 'db_password', '', []))
        ->toThrow(RuntimeException::class);
});

it('refuses a stored value that is not a string', function (mixed $value): void {
    // The write side has no matching test: the cast declares the written type
    // as string, so anything else is a static-analysis failure rather than a
    // runtime path. The read side has to cope with whatever is in the column.
    expect(fn () => passwordCast()->get(new Tenant, 'db_password', $value, []))
        ->toThrow(RuntimeException::class);
})->with([[123], [['array']], [true]]);

it('fails closed when the stored value cannot be decrypted', function (): void {
    // A row written under a different APP_KEY, or changed outside the
    // application. There is no fallback: a tenant connection that cannot read
    // its password must not open.
    expect(fn () => passwordCast()->get(new Tenant, 'db_password', 'not-a-payload', []))
        ->toThrow(RuntimeException::class);
});

it('puts neither the password nor the ciphertext in a failure message', function (): void {
    // This exception is reported and logged.
    $ciphertext = Crypt::encryptString(CAST_PASSWORD);
    $corrupted = strrev($ciphertext);

    try {
        passwordCast()->get(new Tenant, 'db_password', $corrupted, []);
    } catch (RuntimeException $exception) {
        $message = $exception->getMessage();

        expect($message)->not->toContain(CAST_PASSWORD)
            ->and($message)->not->toContain($corrupted)
            ->and($message)->not->toContain($ciphertext)
            ->and($message)->toContain('db_password');

        return;
    }

    // Reached only if nothing was thrown.
    expect(false)->toBeTrue();
});

it('names the tenant by its key only', function (): void {
    // Not by name or subdomain: an exception message is the wrong place for
    // tenant identity.
    $tenant = new Tenant;
    $tenant->forceFill(['id' => 42, 'name' => 'Demo Practice', 'subdomain' => 'demo']);

    try {
        passwordCast()->get($tenant, 'db_password', 'not-a-payload', []);
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toContain('[42]')
            ->and($exception->getMessage())->not->toContain('Demo Practice')
            ->and($exception->getMessage())->not->toContain('demo');

        return;
    }

    expect(false)->toBeTrue();
});
