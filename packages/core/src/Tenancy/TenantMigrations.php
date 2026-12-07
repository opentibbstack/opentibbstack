<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use Illuminate\Console\OutputStyle;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Migrations\Migrator;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Runs the tenant migrations inside one tenant's database (Phase 1 deliverable
 * 4, task T6; shared with task T3a).
 *
 * The counterpart of `LandlordMigrations`: migrations are split into a landlord
 * folder and a tenant folder (AGENTS.md rule 23), each side runs on its own
 * connection, and this is the one place that pairs the tenant folder with the
 * tenant connection. The connection is not named here at all — it is whatever
 * the switch-tenant task pointed at when the tenant was made current — which is
 * the connection half of AGENTS.md rule 5.
 *
 * This class runs the migrations **for one tenant**. Task T3a adds the command
 * that iterates every tenant and calls this; T6 needs it for exactly one, as
 * the step between creating a tenant's database and letting anybody in.
 *
 * ## Three things worth knowing
 *
 *  - **It makes the tenant current and gives that up again.** The migrator and
 *    the schema builder both resolve the tenant connection by name, and that
 *    connection only has a database and credentials while a tenant is current.
 *    The `finally` is what stops a failed migration leaving a tenant current in
 *    the process that ran it.
 *  - **It runs as the tenant's own MySQL account**, because that is what the
 *    connection authenticates as. So a tenant whose grants are wrong fails here
 *    rather than on a practice's first request.
 *  - **An empty folder is a success, not a no-op.** Phase 1 ships no tenant
 *    migrations: the folder exists and holds nothing until task T3a. The
 *    migration repository is still created, so the new database comes out of
 *    creation holding its `migrations` table — which is also the cheapest
 *    possible proof that the account can write to its own database.
 *
 * No statement policy bypass is taken and none is needed. A bypass widens what a
 * *protected* table accepts, and the only protected table in Phase 1 is the
 * landlord audit table, which no tenant migration names. The per-tenant audit
 * table of Phase 4 will need one, under the same pattern `LandlordMigrations`
 * uses.
 *
 * Internal (decision 0014 section 3), and not sealed: the failure tests
 * substitute this step through the container to prove the rollback path for a
 * migration that fails, while Phase 1 ships no migration that could fail. There
 * is no test-only branch in this class.
 */
class TenantMigrations
{
    /**
     * The tenant migration folder, relative to the application's database
     * directory.
     */
    public const string PATH = 'migrations/tenant';

    public static function path(Application $app): string
    {
        return $app->databasePath(self::PATH);
    }

    public function __construct(
        private readonly Migrator $migrator,
        private readonly Application $app,
    ) {}

    /**
     * Run every pending tenant migration inside this tenant's database.
     *
     * @return list<string> The migrations that ran, as the migrator reported
     *                      them. Empty when there was nothing pending.
     */
    public function runFor(Tenant $tenant, ?OutputStyle $output = null): array
    {
        $this->migrator->setOutput($output ?? new OutputStyle(new ArrayInput([]), new NullOutput));

        $path = self::path($this->app);
        $migrator = $this->migrator;

        $tenant->makeCurrent();

        try {
            /** @var list<string> $ran */
            $ran = $migrator->usingConnection(
                TenantConnection::NAME,
                static function () use ($migrator, $path): array {
                    if (! $migrator->repositoryExists()) {
                        $migrator->getRepository()->createRepository();
                    }

                    return $migrator->run([$path]);
                },
            );

            return $ran;
        } finally {
            $tenant->forget();
        }
    }
}
