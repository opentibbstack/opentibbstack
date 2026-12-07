<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use OpenTibbStack\Core\Database\TenantAccountHost;

/*
 * Where a tenant's MySQL account may connect from (Phase 1 deliverable 4, task
 * T6).
 *
 * The value is fail-closed outside local and testing, in the same shape as
 * OTS_CENTRAL_DOMAIN: a platform that defaulted it would let every tenant
 * account connect from anywhere, which is the opposite of what decision 0002
 * describes.
 */

it('defaults to the local wildcard in local and testing only', function (string $environment): void {
    expect(TenantAccountHost::fromConfigValue(null, $environment)->value)
        ->toBe(TenantAccountHost::LOCAL_DEFAULT);
})->with(['local', 'testing']);

it('refuses to default anywhere else', function (string $environment): void {
    expect(fn (): TenantAccountHost => TenantAccountHost::fromConfigValue(null, $environment))
        ->toThrow(RuntimeException::class, TenantAccountHost::ENV_KEY)
        ->and(fn (): TenantAccountHost => TenantAccountHost::fromConfigValue('', $environment))
        ->toThrow(RuntimeException::class, 'it is not set');
})->with(['production', 'staging']);

it('refuses the wildcard outside local and testing', function (): void {
    expect(fn (): TenantAccountHost => TenantAccountHost::fromConfigValue('%', 'production'))
        ->toThrow(RuntimeException::class, 'connect from anywhere');
});

it('accepts a host, an address and a MySQL pattern', function (string $value): void {
    expect(TenantAccountHost::fromConfigValue($value, 'production')->value)->toBe($value);
})->with(['app01.internal', '10.0.0.7', '10.0.0.%', 'localhost']);

it('refuses anything that could break out of the quoted literal', function (mixed $value): void {
    expect(fn (): TenantAccountHost => TenantAccountHost::fromConfigValue($value, 'production'))
        ->toThrow(RuntimeException::class, 'MySQL would accept');
})->with([
    'single quote' => ["app'01"],
    'backslash' => ['app\\01'],
    'backtick' => ['app`01'],
    'space' => ['app 01'],
    'semicolon' => ['app01;'],
    'not a string' => [7],
    'too long' => [str_repeat('a', 256)],
]);
