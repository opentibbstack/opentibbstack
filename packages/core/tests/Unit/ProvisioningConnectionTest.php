<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Database\DatabaseManager;
use OpenTibbStack\Core\Database\ProvisioningConnection;
use Tests\TestCase;

uses(TestCase::class);

/*
 * The connection tenant provisioning runs on (Phase 1 deliverable 4, task T6).
 *
 * Everything here runs against a configuration repository built in the test, so
 * nothing can leave the booted application's connections pointed somewhere else.
 * The database manager is the real one: purging a connection that was never
 * opened is a no-op, and a stub would prove nothing about the one call that
 * matters.
 */

/**
 * @param  array<string, mixed>  $provisioning
 * @param  array<string, mixed>  $landlord
 */
function t6Config(array $provisioning, array $landlord = []): Repository
{
    return new Repository([
        'database' => [
            'connections' => [
                ProvisioningConnection::NAME => array_replace([
                    'driver' => 'mysql',
                    'host' => null,
                    'port' => null,
                    'database' => null,
                    'username' => null,
                    'password' => null,
                ], $provisioning),
                'landlord' => array_replace([
                    'driver' => 'mysql',
                    'host' => '127.0.0.1',
                    'port' => '3306',
                    'database' => 'ots_landlord',
                    'username' => 'ots',
                    'password' => 'landlord-password',
                ], $landlord),
            ],
        ],
    ]);
}

function t6Connection(Repository $config, string $environment): ProvisioningConnection
{
    return new ProvisioningConnection(
        $config,
        static fn (): DatabaseManager => app(DatabaseManager::class),
        $environment,
    );
}

it('uses its own credentials when they are configured', function (): void {
    $config = t6Config([
        'host' => 'db01.internal',
        'port' => '3307',
        'database' => 'ots_landlord',
        'username' => 'ots_provisioner',
        'password' => 'provisioning-password',
    ]);

    expect(t6Connection($config, 'production')->prepare())->toBe(ProvisioningConnection::NAME);

    $resolved = $config->get('database.connections.'.ProvisioningConnection::NAME);

    expect($resolved['username'])->toBe('ots_provisioner')
        ->and($resolved['host'])->toBe('db01.internal')
        // Nothing of the landlord connection leaked in over a configured value.
        ->and($resolved['password'])->toBe('provisioning-password');
});

it('falls back to the landlord credentials in local and testing', function (string $environment): void {
    $config = t6Config([]);

    t6Connection($config, $environment)->prepare();

    $resolved = $config->get('database.connections.'.ProvisioningConnection::NAME);

    expect($resolved['username'])->toBe('ots')
        ->and($resolved['host'])->toBe('127.0.0.1')
        ->and($resolved['database'])->toBe('ots_landlord')
        ->and($resolved['password'])->toBe('landlord-password');
})->with(['local', 'testing']);

it('refuses to fall back anywhere else, naming the variables to set', function (string $environment): void {
    $config = t6Config([]);

    expect(fn (): string => t6Connection($config, $environment)->prepare())
        ->toThrow(RuntimeException::class, 'DB_PROVISION_USERNAME');
})->with(['production', 'staging']);

it('names the credential it refuses to borrow', function (): void {
    expect(fn (): string => t6Connection(t6Config([]), 'production')->prepare())
        ->toThrow(RuntimeException::class, 'must not be the one serving requests');
});

it('refuses a half-configured connection outside local and testing', function (): void {
    // Host and database set, username missing: the fallback is all-or-nothing
    // only in local and testing, and here it is a refusal rather than a quiet
    // mix of two credentials.
    $config = t6Config([
        'host' => 'db01.internal',
        'database' => 'ots_landlord',
    ]);

    expect(fn (): string => t6Connection($config, 'production')->prepare())
        ->toThrow(RuntimeException::class, 'is missing [username]');
});

it('refuses a connection that is not configured at all', function (): void {
    $config = new Repository(['database' => ['connections' => []]]);

    expect(fn (): string => t6Connection($config, 'local')->prepare())
        ->toThrow(RuntimeException::class, 'is not configured in config/database.php');
});

it('keeps an empty provisioning password out of the fallback when it is deliberate', function (): void {
    // A developer MySQL account with no password is a real local setup, so an
    // empty password is not what triggers the fallback: the username is.
    $config = t6Config([
        'host' => '127.0.0.1',
        'database' => 'ots_landlord',
        'username' => 'ots_provisioner',
        'password' => '',
    ], ['password' => 'landlord-password']);

    t6Connection($config, 'local')->prepare();

    $resolved = $config->get('database.connections.'.ProvisioningConnection::NAME);

    expect($resolved['username'])->toBe('ots_provisioner')
        ->and($resolved['password'])->toBe('');
});
