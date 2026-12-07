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
use OpenTibbStack\Core\Tenancy\SwitchTenantDatabase;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use Spatie\Multitenancy\Contracts\IsTenant;
use Spatie\Multitenancy\Models\Tenant as SpatieTenant;
use Spatie\Multitenancy\Tasks\SwitchTenantTask;
use Tests\TestCase;

uses(TestCase::class);

/*
 * The switch-tenant task itself (Phase 1 deliverable 5, task T5b).
 *
 * TenantConnectionTest covers what is decided about a tenant row. This file
 * covers the vendor contract: that the task is the shape spatie calls, that it
 * refuses a tenant model that cannot carry a MySQL user, and that it moves the
 * connection in both directions.
 */

/**
 * A task wired to a throwaway configuration repository, so a switch here cannot
 * leave the booted application pointed at a tenant.
 *
 * @return array{SwitchTenantDatabase, Repository}
 */
function t5bTask(): array
{
    $config = new Repository([
        'database' => [
            'connections' => [
                TenantConnection::NAME => [
                    'driver' => 'mysql',
                    'database' => '',
                    'username' => '',
                    'password' => '',
                ],
            ],
        ],
    ]);

    $connection = TenantConnection::snapshotFrom(
        $config,
        static fn (): DatabaseManager => app(DatabaseManager::class),
        static fn (): ConnectionFactory => app(ConnectionFactory::class),
    );

    return [new SwitchTenantDatabase($connection), $config];
}

function t5bTaskTenant(): Tenant
{
    $tenant = new Tenant;

    $tenant->forceFill([
        'id' => 3,
        'subdomain' => 'demo',
        'database' => 'ots_t_3',
        'db_username' => 'ots_t_3',
        'db_password' => 'a-tenant-database-password',
    ]);

    return $tenant;
}

it('is the switch-tenant task spatie calls', function (): void {
    $task = new ReflectionClass(SwitchTenantDatabase::class);

    expect($task->isFinal())->toBeTrue()
        ->and($task->implementsInterface(SwitchTenantTask::class))->toBeTrue();
});

it('resolves from the container with its connection already wired', function (): void {
    // TasksCollection builds each task with app()->makeWith(), so the task has
    // to be constructible without arguments.
    expect(app(SwitchTenantDatabase::class))->toBeInstanceOf(SwitchTenantDatabase::class)
        ->and(app(SwitchTenantDatabase::class))->toBe(app(SwitchTenantDatabase::class));
});

it('points the connection at the tenant when it is made current', function (): void {
    [$task, $config] = t5bTask();

    $task->makeCurrent(t5bTaskTenant());

    expect($config->get('database.connections.'.TenantConnection::NAME.'.database'))->toBe('ots_t_3')
        ->and($config->get('database.connections.'.TenantConnection::NAME.'.username'))->toBe('ots_t_3')
        ->and($config->get('database.connections.'.TenantConnection::NAME.'.password'))
        ->toBe('a-tenant-database-password');
});

it('returns the connection to the fail-closed template when the tenant is forgotten', function (string $key): void {
    [$task, $config] = t5bTask();

    $task->makeCurrent(t5bTaskTenant());
    $task->forgetCurrent();

    expect($config->get('database.connections.'.TenantConnection::NAME.'.'.$key))->toBe('');
})->with(['database', 'username', 'password']);

it('refuses a tenant model that carries no MySQL user of its own', function (): void {
    // IsTenant promises a database name and nothing more. Spatie's own model
    // would hand this task the encrypted password as if it were the password.
    [$task] = t5bTask();

    $task->makeCurrent(new SpatieTenant);
})->throws(TenantDatabaseUnusable::class, 'is not the OTS landlord tenant model');

it('accepts a subclass of the OTS tenant model', function (): void {
    // Published models are extendable public API (decision 0014 section 1), and
    // TenancyServiceProvider accepts a subclass for that reason.
    [$task, $config] = t5bTask();

    $subclass = new class extends Tenant {};

    $subclass->forceFill([
        'id' => 4,
        'database' => 'ots_t_4',
        'db_username' => 'ots_t_4',
        'db_password' => 'pw',
    ]);

    $task->makeCurrent($subclass);

    expect($config->get('database.connections.'.TenantConnection::NAME.'.database'))->toBe('ots_t_4');
});

it('names the refused class without touching the connection', function (): void {
    [$task, $config] = t5bTask();

    $other = new class extends SpatieTenant implements IsTenant {};

    try {
        $task->makeCurrent($other);

        $this->fail('A tenant model that is not the OTS one was not refused.');
    } catch (TenantDatabaseUnusable $refusal) {
        expect($refusal->getMessage())->toContain($other::class)
            ->and($config->get('database.connections.'.TenantConnection::NAME.'.database'))->toBe('');
    }
});
