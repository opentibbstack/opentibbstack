<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenancyServiceProvider;
use RuntimeException;
use Throwable;

/**
 * Two real tenant databases, each with its own MySQL user, for the tests that
 * have to prove the tenant connection actually moves (Phase 1 task T5b).
 *
 * Phase 1 task T7 replaces this with the full tenant-isolation harness, and
 * task T6 ships the command that creates a tenant's database and user for real.
 * This is the smallest thing that can prove T5b before either exists: two
 * databases, two accounts, one probe table each, one row each.
 *
 * ## Why it creates MySQL users rather than reusing the development account
 *
 * `tenants.db_username` is UNIQUE, because two tenants sharing a MySQL user is
 * an isolation break rather than a cosmetic clash. So two tenant rows cannot
 * both name the development account, and a harness that wants two tenants has
 * to create two accounts. Each one is granted on its own database and nowhere
 * else, which is what decision 0003 requires of a real tenant user.
 *
 * **This harness does not prove that tenant A's user is refused on tenant B's
 * database.** That is a Phase 1 acceptance check, it belongs to task T6, which
 * creates the users, and task T7, which owns the isolation suite. What is
 * proved here is narrower and is exactly T5b's deliverable: the connection is
 * pointed at the right database, as the right user, and nothing of one tenant's
 * connection survives into another's.
 *
 * ## What it never does
 *
 * It never drops either database. `DROP DATABASE` is refused by the statement
 * policy on every guarded connection, under every bypass purpose, because no
 * per-table rule can see which tables a dropped database destroys (task T-A1).
 * Both databases are therefore created once and left in place, and the tables
 * inside them are dropped and rebuilt per test. Removing them is a manual job;
 * `skeleton/README.md` says so.
 *
 * ## Idempotent, so a second run and a fresh database behave the same
 *
 * `CREATE DATABASE IF NOT EXISTS`, then `CREATE USER IF NOT EXISTS` followed by
 * `ALTER USER` to pin the password whatever a previous run left behind, then
 * `GRANT`, which is idempotent by nature. Nothing here reads the previous
 * state, so there is no cold path and warm path to keep in step.
 *
 * ## What it needs, and what happens when it is not there
 *
 * The development MySQL account needs privileges on the `ots_` database pattern
 * with `GRANT OPTION`, plus `CREATE USER`, which is the one grant that cannot be
 * scoped to a database pattern because accounts are not database-level objects.
 * `skeleton/README.md` carries the exact two grants. Missing either fails
 * loudly, naming the privilege: a test that quietly skipped itself would report
 * tenant switching as proved when nothing had been proved (AGENTS.md rule 27).
 */
trait CreatesTenantDatabases
{
    /**
     * Throwaway credentials for two throwaway accounts on a `_testing`
     * database. Not a secret, never reused outside the test suite, and the same
     * kind of value as the MySQL root password in `.github/workflows/ci.yml`.
     * They are never written to a log and never put into an exception message.
     *
     * Private, and the only two values the harness keeps to itself. Every other
     * name is on {@see TenantProbe}, where a test can read it.
     */
    private const string PASSWORD_A = 'ots-tenant-a-testing-password';

    private const string PASSWORD_B = 'ots-tenant-b-testing-password';

    protected Tenant $tenantA;

    protected Tenant $tenantB;

    /**
     * Build both tenant databases, both accounts and both tenant rows, and
     * leave no tenant current.
     *
     * Called explicitly from a `beforeEach`, not through a `setUp` hook, so it
     * cannot run before the landlord schema that
     * {@see RefreshesLandlordDatabase} rebuilds. Trait setup order is not
     * something to bet a test database on.
     */
    protected function createTenantDatabases(): void
    {
        $this->guardTenantTestDatabases();

        $this->createDatabases();
        $this->createAccounts();

        Tenant::forgetCurrent();

        $this->tenantA = $this->seedTenant(
            'tenant-a',
            TenantProbe::DATABASE_A,
            TenantProbe::USERNAME_A,
            self::PASSWORD_A,
        );

        $this->tenantB = $this->seedTenant(
            'tenant-b',
            TenantProbe::DATABASE_B,
            TenantProbe::USERNAME_B,
            self::PASSWORD_B,
        );

        $this->buildProbeTable($this->tenantA, TenantProbe::MARKER_A);
        $this->buildProbeTable($this->tenantB, TenantProbe::MARKER_B);

        Tenant::forgetCurrent();
    }

    /**
     * Read the probe table on whatever tenant is current.
     *
     * Deliberately one query on the tenant connection with no database named
     * anywhere: if the connection has not moved, this reads the wrong tenant's
     * row, which is the whole thing under test.
     *
     * @return list<string>
     */
    protected function probeMarkers(): array
    {
        return DB::connection(TenancyServiceProvider::CONNECTION)
            ->table(TenantProbe::TABLE)
            ->orderBy('marker')
            ->pluck('marker')
            ->map(static fn (mixed $marker): string => (string) $marker)
            ->values()
            ->all();
    }

    /**
     * The database the tenant connection is actually attached to right now.
     */
    protected function liveTenantDatabase(): string
    {
        return (string) DB::connection(TenancyServiceProvider::CONNECTION)->getDatabaseName();
    }

    /**
     * The MySQL account the tenant connection is actually authenticated as.
     */
    protected function liveTenantUser(): string
    {
        $user = DB::connection(TenancyServiceProvider::CONNECTION)->selectOne('select current_user() as who');

        $who = is_object($user) ? ($user->who ?? '') : '';

        // MySQL reports current_user() as account@host. The account is what
        // identifies the tenant's own user.
        return explode('@', (string) $who)[0];
    }

    /**
     * Neither of these may be anything but a throwaway database.
     */
    private function guardTenantTestDatabases(): void
    {
        $environment = app()->environment();

        if ($environment !== 'testing') {
            throw new RuntimeException(
                "Refusing to create tenant databases: the environment is [{$environment}], not testing.",
            );
        }

        foreach ([TenantProbe::DATABASE_A, TenantProbe::DATABASE_B] as $database) {
            if (! str_ends_with($database, '_testing')) {
                throw new RuntimeException(
                    "Refusing to create tenant database [{$database}]: it does not end in _testing.",
                );
            }
        }
    }

    /**
     * Create both tenant databases, and say what is missing when it cannot.
     *
     * Every statement is a literal. Nothing is built from a variable, so there
     * is no string concatenation anywhere near a database identifier
     * (AGENTS.md rule 21).
     */
    private function createDatabases(): void
    {
        $this->runSetupStatements(
            [
                'CREATE DATABASE IF NOT EXISTS `ots_tenant_a_testing` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
                'CREATE DATABASE IF NOT EXISTS `ots_tenant_b_testing` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
            ],
            'Could not create the tenant test databases. The MySQL account this suite connects as needs '
            .'CREATE on the `ots_` database pattern, because task T5b has to prove the tenant connection '
            .'reaches a real second database and tasks T6 and T7, which create tenant databases for real, '
            .'have not landed yet. skeleton/README.md, under Databases, carries the exact grant. This test '
            .'is never skipped (AGENTS.md rule 27).',
        );
    }

    /**
     * Create both tenant MySQL accounts and grant each on its own database
     * only.
     *
     * `CREATE USER IF NOT EXISTS` leaves an existing account's password alone,
     * so `ALTER USER` follows it to pin the password whatever a previous run
     * left behind.
     *
     * The underscores in the granted database are escaped, and that is load
     * bearing rather than decoration. The database argument of `GRANT` is a
     * pattern, not a name: unescaped, `ots_tenant_a_testing` makes every `_` a
     * single-character wildcard, so it would also cover `otsXtenantYaZtesting`
     * and is therefore a *wider* grant than the development account is allowed
     * to hand out. MySQL refuses that with "Access denied ... to database".
     * Escaped, the pattern matches exactly the one database that exists, which
     * is both what is meant and what the account may grant.
     */
    private function createAccounts(): void
    {
        $this->runSetupStatements(
            [
                "CREATE USER IF NOT EXISTS 'ots_t_a_testing'@'%' IDENTIFIED BY 'ots-tenant-a-testing-password'",
                "ALTER USER 'ots_t_a_testing'@'%' IDENTIFIED BY 'ots-tenant-a-testing-password'",
                "GRANT ALL PRIVILEGES ON `ots\_tenant\_a\_testing`.* TO 'ots_t_a_testing'@'%'",
                "CREATE USER IF NOT EXISTS 'ots_t_b_testing'@'%' IDENTIFIED BY 'ots-tenant-b-testing-password'",
                "ALTER USER 'ots_t_b_testing'@'%' IDENTIFIED BY 'ots-tenant-b-testing-password'",
                "GRANT ALL PRIVILEGES ON `ots\_tenant\_b\_testing`.* TO 'ots_t_b_testing'@'%'",
            ],
            'Could not create the MySQL accounts for the tenant test databases. The account this suite '
            .'connects as needs CREATE USER, and GRANT OPTION on the `ots_` database pattern. Each tenant '
            .'has its own MySQL user (decision 0003) and tenants.db_username is UNIQUE, so two tenant rows '
            .'cannot share the development account and the harness has to create two. skeleton/README.md, '
            .'under Databases, carries the exact grants. This test is never skipped (AGENTS.md rule 27).',
        );
    }

    /**
     * Run the setup statements on the landlord connection, turning a privilege
     * failure into an instruction.
     *
     * The explanation names the privileges and never the credential: a password
     * never reaches an exception message (AGENTS.md rules 11 and 12).
     *
     * The driver's own reason is read from the PDOException underneath the
     * QueryException, not from the QueryException itself. Laravel appends the
     * statement to its own message, and one of these statements carries the
     * test account's password; the PDO message carries the reason and no SQL.
     *
     * @param  list<string>  $statements
     */
    private function runSetupStatements(array $statements, string $explanation): void
    {
        $connection = DB::connection(LandlordMigrations::CONNECTION);

        try {
            foreach ($statements as $statement) {
                $connection->statement($statement);
            }
        } catch (QueryException $exception) {
            $reason = $exception->getPrevious()?->getMessage() ?? 'no reason reported by the driver';

            throw new RuntimeException($explanation.' MySQL said: '.$reason, previous: $exception);
        }
    }

    /**
     * One tenant row. `state` and the infrastructure columns are set
     * explicitly: they are not fillable, and the creation command (task T6) is
     * what sets them in production.
     */
    private function seedTenant(string $subdomain, string $database, string $username, string $password): Tenant
    {
        $tenant = new Tenant;

        $tenant->forceFill([
            'name' => 'Tenant switch probe '.$subdomain,
            'subdomain' => $subdomain,
            'database' => $database,
            'db_username' => $username,
            'db_password' => $password,
            'state' => TenantState::Active,
        ]);

        $tenant->save();

        return $tenant;
    }

    /**
     * Rebuild the probe table inside one tenant's database, with one row that
     * names that tenant.
     *
     * The tables are dropped rather than the database: see the class docblock.
     * This runs as the tenant's own MySQL user, through the connection the
     * switch-tenant task just set up, so it also proves the account can reach
     * its own database before any assertion depends on it.
     */
    private function buildProbeTable(Tenant $tenant, string $marker): void
    {
        $tenant->makeCurrent();

        try {
            $schema = Schema::connection(TenancyServiceProvider::CONNECTION);

            $schema->dropAllTables();

            $schema->create(TenantProbe::TABLE, static function (Blueprint $table): void {
                $table->id();
                $table->string('marker', 64);
            });

            DB::connection(TenancyServiceProvider::CONNECTION)
                ->table(TenantProbe::TABLE)
                ->insert(['marker' => $marker]);
        } catch (Throwable $exception) {
            throw new RuntimeException(sprintf(
                'Could not build the probe table in tenant database [%s] as its own MySQL user. The account '
                .'needs full privileges on that one database and nothing else (decision 0003).',
                $tenant->database,
            ), previous: $exception);
        }
    }
}
