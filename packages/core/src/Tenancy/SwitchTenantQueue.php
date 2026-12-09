<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use Illuminate\Contracts\Config\Repository;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Spatie\Multitenancy\Contracts\IsTenant;
use Spatie\Multitenancy\Tasks\SwitchTenantTask;

/**
 * Writes the current tenant's queue name into the configuration (Phase 1
 * deliverable 5, task T9).
 *
 * The fourth of the tasks `multitenancy.switch_tenant_tasks` points at, after
 * the database connection, the cache and the session. File storage is the fifth
 * and lands in Phase 7.
 *
 * ## This task enforces nothing. Read that again
 *
 * Unlike the other three, this task is **informational**. It sets
 * `queue.connections.<default>.queue` to `ots-t-<id>` while a tenant is current
 * and back to `ots-central` when none is, and that value has exactly two
 * readers:
 *
 *  - a plain `php artisan queue:work` with no `--queue`, which reads it at start
 *    to decide which queue to consume;
 *  - an operator looking at configuration, or `php artisan config:show queue`.
 *
 * Nothing else reads it. In particular
 * `OpenTibbStack\Core\Queue\OtsRedisQueue` — which is what actually keeps one
 * practice's jobs off another's list — **never reads `$this->default`**, and
 * `$this->default` is where this configuration value ends up. The enforcement is
 * entirely in that class, at the moment a queue name is resolved, because a
 * value baked into a connection when it was first resolved cannot follow a
 * tenant: `Illuminate\Queue\QueueManager` caches its connections and offers no
 * way to purge one, so a task that only rewrote configuration would be ignored
 * by every already-resolved connection. That was measured, and it is why the
 * enforcement is not here.
 *
 * So: do not read this class as the thing that scopes the queue, do not add a
 * test that proves tenancy through it, and do not remove `OtsRedisQueue` on the
 * strength of it. What it is good for is that `queue:work` and an operator see
 * the same name the framework is using.
 *
 * It is registered as a switch-tenant task for a second reason worth stating:
 * `Tests\Isolation\IsolationRegistry` maps registered tasks to surfaces and the
 * coverage test pins that list, so the queue appears in the registry where a
 * reviewer looks for the five surfaces of MASTERPLAN Phase 1 deliverable 5,
 * rather than being wired somewhere the registry cannot see.
 *
 * ## Why the reset is a name and not the configured value
 *
 * `forgetCurrent()` writes `ots-central`, not whatever the configuration file
 * held. The same choice `SwitchTenantCache` made for `ots:central:` over the
 * empty prefix: a process that has forgotten its tenant must work in a space no
 * tenant writes to, rather than in a name that might be one.
 *
 * Internal (decision 0014 section 3).
 */
final class SwitchTenantQueue implements SwitchTenantTask
{
    public function __construct(private readonly Repository $config) {}

    public function makeCurrent(IsTenant $tenant): void
    {
        if (! $tenant instanceof Tenant) {
            // The same second wall as the other tasks: TenancyServiceProvider
            // already refuses a configured model that is not the OTS one, so
            // this catches a tenant built past the configuration.
            $this->write(TenantQueue::CENTRAL);

            return;
        }

        $this->write(TenantQueue::forTenant($tenant));
    }

    public function forgetCurrent(): void
    {
        $this->write(TenantQueue::CENTRAL);
    }

    /**
     * Write the name onto the default queue connection.
     */
    private function write(string $queue): void
    {
        $connection = $this->config->get('queue.default');

        if (! is_string($connection) || $connection === '') {
            return;
        }

        $this->config->set('queue.connections.'.$connection.'.queue', $queue);
    }
}
