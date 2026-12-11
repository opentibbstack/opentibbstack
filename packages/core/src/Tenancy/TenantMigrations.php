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
use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Exceptions\TenantDatabaseUnusable;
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
 * This class runs the migrations **for one tenant**. `MigrateTenantsCommand`
 * (task T3a) is the command that iterates every tenant and calls this; T6 needs
 * it for exactly one, as the step between creating a tenant's database and
 * letting anybody in.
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
 *    migrations: the folder exists and holds nothing, and task T3a did not add
 *    one — it added the command that runs whatever is there. The migration
 *    repository is still created, so the new database comes out of creation
 *    holding its `migrations` table — which is also the cheapest possible proof
 *    that the account can write to its own database.
 *
 * No statement policy bypass is taken and none is needed. A bypass widens what a
 * *protected* table accepts, and the only protected table in Phase 1 is the
 * landlord audit table, which no tenant migration names. The per-tenant audit
 * table of Phase 4 will need one, under the same pattern `LandlordMigrations`
 * uses.
 *
 * ## The one thing that does need a window (task T10)
 *
 * A tenant whose state refuses writes refuses schema changes with everything
 * else, and two ordinary jobs run inside exactly such a tenant: `CreateTenant`
 * migrates a tenant while its row is still `suspended`, and `ots:migrate-tenants`
 * covers `read-only` tenants by default. So {@see runFor()} runs inside
 * {@see TenantWriteGate::during()}, and this class is the only code in the
 * repository that may open that window —
 * `skeleton/tests/Architecture/TenantMaintenanceAllowlistTest.php` fails if a
 * second caller appears.
 *
 * **What the window means.** It lets a reviewed tenant migration create, alter,
 * rename or drop schema inside a tenant whose state refuses every other write —
 * a suspended tenant being created, or a read-only tenant being brought up to
 * date. It is platform maintenance on a practice's database while that practice
 * cannot write to it, so what runs inside it is only as safe as the migration
 * being run. It is not an off-switch: inside it the gate still refuses UPDATE,
 * every verb a migration does not need, a multi-statement string, an INSERT
 * whose target is any table but the migrator's own, and every DELETE but the
 * plain single-table form against that table — a multi-table DELETE names its
 * targets before `FROM`, so it is refused whatever `FROM` says. The window adds
 * nothing at all for an active tenant, which the gate never restricts.
 *
 * {@see assertReachable()} and {@see statusFor()} take no window and need none:
 * both read.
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
        private readonly TenantWriteGate $gate,
    ) {}

    /**
     * Prove this tenant's own MySQL account can reach this tenant's own
     * database, before anything is migrated into it.
     *
     * This exists so that `MigrateTenantsCommand` can tell a tenant it cannot
     * reach from a migration that failed, and say which it was. Both arrive as
     * a throw from `runFor()` and a caller cannot tell them apart from the
     * exception type: a `QueryException` is what an account that does not exist
     * produces *and* what a migration with broken SQL produces. Guessing from
     * the driver's SQLSTATE would be guessing. Asking first is not.
     *
     * The probe is one metadata read: `repositoryExists()`, which is
     * `hasTable()` on the schema builder of the tenant connection. It runs
     * through the connection, so the statement policy sees it (task T-A1); it
     * builds no SQL, touches no PDO handle and reads no row, so it needs none
     * of the calls `phpstan-disallowed.neon` keeps inside
     * `OpenTibbStack\Core\Database`. It writes nothing, and it **repairs
     * nothing**: a tenant with no account, no database or no grants fails here
     * and is reported, never fixed (the orphan detector, task T6a, is what
     * reports leftovers; no code path creates or drops a tenant database).
     *
     * The cost is one extra connection resolve and one `hasTable()` per tenant,
     * because `runFor()` makes the tenant current again afterwards. That is the
     * price of an exact answer rather than an inferred one.
     *
     * @throws TenantDatabaseUnusable When the tenant *row* cannot produce a
     *                                connection at all, which
     *                                `SwitchTenantDatabase` refuses up front.
     * @throws QueryException When the driver cannot reach the database with
     *                        that tenant's own credentials.
     */
    public function assertReachable(Tenant $tenant): void
    {
        $migrator = $this->migrator;

        $tenant->makeCurrent();

        try {
            $migrator->usingConnection(
                TenantConnection::NAME,
                static function () use ($migrator): void {
                    $migrator->repositoryExists();
                },
            );
        } finally {
            $tenant->forget();
        }
    }

    /**
     * How many tenant migrations have run inside this tenant's database, and how
     * many are still pending (task T12).
     *
     * The read half of this class, and the one question `ots:tenant-status`
     * exists to answer: "which tenants are behind". It cannot be answered from
     * the MySQL catalogue, which lists tables and not the rows inside the
     * migration repository, so it is answered where the answer lives — inside
     * each tenant's own database, as that tenant's own MySQL account, which is
     * also what makes an unreachable tenant show up as unreachable rather than
     * as up to date.
     *
     * **It writes nothing and takes no maintenance window.** `runFor()` needs
     * the window because a migration is a write and a non-active tenant refuses
     * writes; this reads. It also does not create the repository: a tenant
     * database with no `migrations` table is reported as such (`repository` is
     * false), because creating one here would be repairing a tenant from a
     * command that reports.
     *
     * The migration files are read from disk and compared against the batches
     * the repository holds, exactly as `MigrateLandlordStatusCommand` compares
     * them for the landlord side, so a tenant cannot be called current by one
     * code path and behind by another.
     *
     * @return array{ran: int, pending: int, repository: bool}
     *
     * @throws TenantDatabaseUnusable When the tenant *row* cannot produce a
     *                                connection at all, which
     *                                `SwitchTenantDatabase` refuses up front.
     * @throws QueryException When the driver cannot reach the database with
     *                        that tenant's own credentials.
     */
    public function statusFor(Tenant $tenant): array
    {
        $migrator = $this->migrator;
        $path = self::path($this->app);

        $tenant->makeCurrent();

        try {
            /** @var array{ran: int, pending: int, repository: bool} $status */
            $status = $migrator->usingConnection(
                TenantConnection::NAME,
                static function () use ($migrator, $path): array {
                    $files = array_keys($migrator->getMigrationFiles([$path]));

                    if (! $migrator->repositoryExists()) {
                        return ['ran' => 0, 'pending' => count($files), 'repository' => false];
                    }

                    $batches = $migrator->getRepository()->getMigrationBatches();

                    $ran = 0;

                    foreach ($files as $name) {
                        if (array_key_exists($name, $batches)) {
                            $ran++;
                        }
                    }

                    return ['ran' => $ran, 'pending' => count($files) - $ran, 'repository' => true];
                },
            );

            return $status;
        } finally {
            $tenant->forget();
        }
    }

    /**
     * Run every pending tenant migration inside this tenant's database.
     *
     * @param  array<string, mixed>  $options  Migrator options, as the console
     *                                         commands pass them: `pretend` to
     *                                         print the SQL instead of running
     *                                         it, `step` to put each migration
     *                                         in its own batch. Empty is the
     *                                         plain run that task T6 needs.
     * @return list<string> The migrations that ran, as the migrator reported
     *                      them. Empty when there was nothing pending.
     */
    public function runFor(Tenant $tenant, ?OutputStyle $output = null, array $options = []): array
    {
        $this->migrator->setOutput($output ?? new OutputStyle(new ArrayInput([]), new NullOutput));

        $path = self::path($this->app);
        $migrator = $this->migrator;

        $tenant->makeCurrent();

        try {
            /** @var list<string> $ran */
            $ran = $this->gate->during(
                TenantMaintenanceKey::forTenantSchema(),
                static fn (): mixed => $migrator->usingConnection(
                    TenantConnection::NAME,
                    static function () use ($migrator, $path, $options): array {
                        if (! $migrator->repositoryExists()) {
                            $migrator->getRepository()->createRepository();
                        }

                        return $migrator->run([$path], $options);
                    },
                ),
            );

            return $ran;
        } finally {
            $tenant->forget();
        }
    }
}
