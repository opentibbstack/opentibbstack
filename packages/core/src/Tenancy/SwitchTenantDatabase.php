<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use OpenTibbStack\Core\Exceptions\TenantDatabaseUnusable;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Spatie\Multitenancy\Contracts\IsTenant;
use Spatie\Multitenancy\Tasks\SwitchTenantTask;

/**
 * The switch-tenant task that makes the current tenant's database the active
 * tenant connection (Phase 1 deliverable 5, task T5b).
 *
 * This is the first of the tasks `multitenancy.switch_tenant_tasks` points at,
 * and the first of the five AGENTS.md rule 8 calls for. The cache and the
 * session followed in task T8 ({@see SwitchTenantCache},
 * {@see SwitchTenantSession}); the queue lands in task T9 and the file storage
 * path in Phase 7, each with the test that can also prove isolation for it.
 *
 * Spatie's own `SwitchTenantDatabaseTask` is not used. It sets the database
 * name on the tenant connection and nothing else, and in OTS each tenant also
 * has its own MySQL user that can reach only that database (decision 0003), so
 * the username and the password have to be switched with it. A task that moved
 * the database name while leaving one shared login in place would authenticate
 * every tenant as the same user, which is the isolation layer decision 0003
 * puts underneath the application.
 *
 * The behaviour lives in `TenantConnection`. This class is the vendor contract
 * and the one check the contract makes necessary.
 *
 * ## Why the model is narrowed here
 *
 * `SwitchTenantTask::makeCurrent()` is handed an `IsTenant`, which promises a
 * database name and nothing more. The MySQL user and its password are columns
 * on the OTS landlord model, with the password behind the
 * `TenantDatabasePassword` cast, so the task has to know it is holding that
 * model. `TenancyServiceProvider` already refuses to boot unless
 * `multitenancy.tenant_model` is that model or a subclass of it, so this check
 * is the second of two walls rather than the only one: it is what refuses a
 * tenant that was built past the configuration, in a test or by an application
 * that resolves the task itself.
 *
 * Internal (decision 0014 section 3). It is named from
 * `skeleton/config/multitenancy.php`, in the same way the tenancy middlewares
 * are named from `skeleton/bootstrap/app.php`: the skeleton is the OTS
 * application layer, and wiring the framework's own tenancy is what both files
 * are for.
 */
final class SwitchTenantDatabase implements SwitchTenantTask
{
    public function __construct(private readonly TenantConnection $connection) {}

    /**
     * @throws TenantDatabaseUnusable
     */
    public function makeCurrent(IsTenant $tenant): void
    {
        if (! $tenant instanceof Tenant) {
            throw TenantDatabaseUnusable::notAnOtsTenant($tenant::class);
        }

        $this->connection->pointAt($tenant);
    }

    public function forgetCurrent(): void
    {
        $this->connection->reset();
    }
}
