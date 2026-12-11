<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use OpenTibbStack\Core\Exceptions\TenantDatabaseUnusable;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use Tests\TestCase;

uses(TestCase::class);

/*
 * Pointing the tenant connection at a tenant (Phase 1 deliverable 5, task
 * T5b).
 *
 * Everything here runs against a configuration repository built in the test,
 * not the application's own, so a test that switches a connection in cannot
 * leave the booted application pointed at something for the next test. The
 * database manager is the real one, because purging a connection that was never
 * opened is a no-op and a stub would prove nothing about the one call that
 * matters.
 *
 * TenantDatabaseSwitchTest in the skeleton is what proves the switch reaches a
 * real second database. This file proves what is decided before it gets there:
 * which tenant rows are refused, that a refusal writes nothing, and that
 * forgetting restores the template exactly.
 */

/**
 * The tenant connection template as config/database.php ships it: a driver, a
 * host, and the three per-tenant values left empty.
 *
 * @param  array<string, mixed>  $overrides
 */
function t5bTemplate(array $overrides = []): Repository
{
    return new Repository([
        'database' => [
            'connections' => [
                TenantConnection::NAME => array_replace([
                    'driver' => 'mysql',
                    'host' => '127.0.0.1',
                    'port' => '3306',
                    'database' => '',
                    'username' => '',
                    'password' => '',
                    'charset' => 'utf8mb4',
                    'strict' => true,
                ], $overrides),
            ],
        ],
    ]);
}

function t5bConnection(Repository $config): TenantConnection
{
    return TenantConnection::snapshotFrom(
        $config,
        static fn (): DatabaseManager => app(DatabaseManager::class),
        static fn (): ConnectionFactory => app(ConnectionFactory::class),
    );
}

/**
 * An unsaved tenant row. Unsaved on purpose: nothing here needs the landlord
 * database, and the cast encrypts the password on the way in exactly as it
 * would on a saved row.
 *
 * @param  array<string, mixed>  $attributes
 */
function t5bTenant(array $attributes = []): Tenant
{
    $tenant = new Tenant;

    $tenant->forceFill(array_replace([
        'id' => 7,
        'subdomain' => 'demo',
        'database' => 'ots_t_7',
        'db_username' => 'ots_t_7',
        'db_password' => 'a-tenant-database-password',
    ], $attributes));

    return $tenant;
}

/**
 * The live connection array, as the manager would read it.
 *
 * @return array<string, mixed>
 */
function t5bLive(Repository $config): array
{
    $connection = $config->get('database.connections.'.TenantConnection::NAME);

    expect($connection)->toBeArray();

    /** @var array<string, mixed> $connection */
    return $connection;
}

it('captures the template and refuses one that carries a per-tenant value', function (string $key): void {
    // A value here would be a shared fallback: a tenant query made with no
    // current tenant would connect to something instead of failing. The
    // refusal happens while the application is still registering.
    t5bConnection(t5bTemplate([$key => 'shared']));
})->with(['database', 'username', 'password'])->throws(RuntimeException::class, 'must not configure');

it('refuses a tenant connection that is not configured at all', function (): void {
    t5bConnection(new Repository(['database' => ['connections' => []]]));
})->throws(RuntimeException::class, 'is not configured in config/database.php');

it('keeps the captured template available as the thing to return to', function (): void {
    $config = t5bTemplate();

    expect(t5bConnection($config)->template())->toBe(t5bLive($config));
});

it('points the connection at the tenant database, user and password', function (): void {
    $config = t5bTemplate();

    t5bConnection($config)->pointAt(t5bTenant());

    $connection = t5bLive($config);

    expect($connection['database'])->toBe('ots_t_7')
        ->and($connection['username'])->toBe('ots_t_7')
        // Read back rather than compared to a literal: what matters is that the
        // decrypted value from the cast arrived, not that this test knows it.
        ->and($connection['password'])->toBe('a-tenant-database-password')
        // Everything else comes from the template, untouched.
        ->and($connection['driver'])->toBe('mysql')
        ->and($connection['strict'])->toBeTrue();
});

it('replaces the whole connection array so no previous tenant value survives', function (): void {
    $config = t5bTemplate();
    $connection = t5bConnection($config);

    $connection->pointAt(t5bTenant(['id' => 1, 'database' => 'ots_t_1', 'db_username' => 'ots_t_1']));
    $connection->pointAt(t5bTenant(['id' => 2, 'database' => 'ots_t_2', 'db_username' => 'ots_t_2']));

    expect(t5bLive($config))->toBe(array_replace($connection->template(), [
        'database' => 'ots_t_2',
        'username' => 'ots_t_2',
        'password' => 'a-tenant-database-password',
    ]));
});

it('restores the template exactly when the tenant is forgotten', function (): void {
    $config = t5bTemplate();
    $connection = t5bConnection($config);
    $template = $connection->template();

    $connection->pointAt(t5bTenant());
    $connection->reset();

    expect(t5bLive($config))->toBe($template);
});

it('refuses a tenant row with a missing or blank per-tenant value', function (string $column, mixed $value): void {
    t5bConnection(t5bTemplate())->pointAt(t5bTenant([$column => $value]));
})->with([
    'no database' => ['database', null],
    'blank database' => ['database', ''],
    'no username' => ['db_username', null],
    'blank username' => ['db_username', ''],
    'no password' => ['db_password', null],
])->throws(TenantDatabaseUnusable::class, 'is missing or blank');

it('refuses a tenant row whose identifiers are not usable identifiers', function (string $column, string $value): void {
    // Not a naming rule: the database name and the username travel into the PDO
    // DSN and into the connector's own statements, where a separator or a quote
    // is syntax rather than data.
    t5bConnection(t5bTemplate())->pointAt(t5bTenant([$column => $value]));
})->with([
    'database with a dsn separator' => ['database', 'ots_t_7;host=elsewhere'],
    'database with a backtick' => ['database', 'ots_t_7`'],
    'database with a space' => ['database', 'ots t_7'],
    'database with a hyphen' => ['database', 'ots-t-7'],
    'database too long' => ['database', str_repeat('a', 65)],
    'username with a dsn separator' => ['db_username', 'ots_t_7;x'],
    'username with a hyphen' => ['db_username', 'ots-t-7'],
    'username too long' => ['db_username', str_repeat('a', 33)],
])->throws(TenantDatabaseUnusable::class, 'is not a usable identifier');

it('refuses an identifier that differs from a valid one only by a trailing newline', function (
    string $column,
    string $value,
): void {
    // One case per pattern. `$` matches immediately before a final newline as
    // well as at the end of the subject, so a pattern anchored with `$` and no
    // `D` modifier accepts a value with one appended (task T12b). Both are
    // anchored with `\z` and `/D` instead.
    t5bConnection(t5bTemplate())->pointAt(t5bTenant([$column => $value]));
})->with([
    'database with a trailing newline' => ['database', "ots_t_7\n"],
    'username with a trailing newline' => ['db_username', "ots_t_7\n"],
])->throws(TenantDatabaseUnusable::class, 'is not a usable identifier');

it('accepts the longest identifiers MySQL allows', function (): void {
    $config = t5bTemplate();

    t5bConnection($config)->pointAt(t5bTenant([
        'database' => str_repeat('a', 64),
        'db_username' => str_repeat('b', 32),
    ]));

    expect(t5bLive($config)['database'])->toBe(str_repeat('a', 64))
        ->and(t5bLive($config)['username'])->toBe(str_repeat('b', 32));
});

it('writes nothing at all when a tenant row is refused', function (array $attributes): void {
    // A half-filled connection — one tenant's database with another's
    // credentials, or a database name with no user — is worse than no
    // connection. Every value is checked before any value is written.
    $config = t5bTemplate();
    $connection = t5bConnection($config);
    $template = $connection->template();

    try {
        $connection->pointAt(t5bTenant($attributes));
    } catch (TenantDatabaseUnusable) {
        // The refusal itself is asserted by the two tests above.
    }

    expect(t5bLive($config))->toBe($template);
})->with([
    'username missing, database present' => [['db_username' => null]],
    'password missing, database and username present' => [['db_password' => null]],
    'password missing, database malformed' => [['database' => 'ots-t-7', 'db_password' => null]],
    'database malformed, everything else fine' => [['database' => 'ots-t-7']],
    'username malformed, everything else fine' => [['db_username' => 'ots-t-7']],
]);

it('names a refused tenant by key and never by name or value', function (): void {
    $tenant = t5bTenant(['id' => 42, 'name' => 'Dr Jane Practitioner', 'database' => 'ots-t-42']);

    try {
        t5bConnection(t5bTemplate())->pointAt($tenant);

        $this->fail('The malformed database name was not refused.');
    } catch (TenantDatabaseUnusable $refusal) {
        // Rule 11 and decision 0015: the tenant name is encrypted data, and the
        // refused value is a string of unknown provenance.
        expect($refusal->getMessage())->toContain('[42]')
            ->and($refusal->getMessage())->not->toContain('Jane')
            ->and($refusal->getMessage())->not->toContain('ots-t-42');
    }
});

it('keeps the tenant database password out of the refusal message', function (): void {
    $tenant = t5bTenant(['database' => 'ots-t-7', 'db_password' => 'super-secret-password']);

    try {
        t5bConnection(t5bTemplate())->pointAt($tenant);

        $this->fail('The malformed database name was not refused.');
    } catch (TenantDatabaseUnusable $refusal) {
        expect($refusal->getMessage())->not->toContain('super-secret-password');
    }
});

it('names an unsaved tenant without a key as unsaved', function (): void {
    $tenant = new Tenant;

    $tenant->forceFill(['database' => 'ots-t-7', 'db_username' => 'ots_t_7', 'db_password' => 'pw']);

    try {
        t5bConnection(t5bTemplate())->pointAt($tenant);

        $this->fail('The malformed database name was not refused.');
    } catch (TenantDatabaseUnusable $refusal) {
        expect($refusal->getMessage())->toContain('[unsaved]');
    }
});
