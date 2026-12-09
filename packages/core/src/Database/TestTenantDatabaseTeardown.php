<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Database;

use Closure;
use Illuminate\Database\DatabaseManager;
use OpenTibbStack\Core\Enums\BypassPurpose;
use RuntimeException;

/**
 * Drops one throwaway tenant database a test created, and nothing else
 * (Phase 1 task T9b, accepted proposal 0002 option D).
 *
 * ## Why this exists
 *
 * Every test that creates a tenant for real used to leave an empty
 * `ots_t_<id>_testing` database behind: the harness takes a fresh random
 * tenant id in every test, because `TenantDatabaseProvisioner` refuses a
 * database that already exists, and nothing in the repository could drop one.
 * `DROP DATABASE` names no table, so no per-table rule can see which protected
 * tables it destroys, and `StatementPolicy` therefore refused it on every
 * guarded connection under every bypass purpose.
 *
 * That is still true of every purpose but one. This class holds the one
 * exception, and holds it as narrowly as it can be held.
 *
 * ## The guards, in the order they run
 *
 *  1. **The environment must be exactly `testing`.** Read from the application
 *     environment at the point the container builds this class, the same way
 *     `TenantDatabaseProvisioner` reads it. Outside testing this class refuses
 *     before it has looked at the name, so the permission does not exist there.
 *  2. **The name must match {@see self::NAME_PATTERN}**: `ots_t_`, digits,
 *     `_testing`, anchored with `\A` and `\z` and the `D` modifier. A plain `$`
 *     would accept `"ots_t_1_testing\n"`; this does not. The pattern admits
 *     only lowercase letters, digits and underscores, so a name reaching the
 *     statement cannot carry a backtick, a space, a semicolon or a comment
 *     sequence — it cannot end the identifier it sits in, and it cannot start
 *     anything after it.
 *  3. **One statement, built after the name has passed.** No `IF NOT EXISTS`
 *     dance, no loop, no second statement: one `DROP DATABASE IF EXISTS` with
 *     one backtick-quoted identifier and no value interpolated anywhere.
 *  4. **StatementPolicy checks all of that again**, from the other side, on the
 *     raw statement text — purpose, environment, no statement separator, and
 *     the whole-statement shape including the backticks. Neither wall trusts
 *     the other.
 *
 * `IF EXISTS` because teardown runs on paths where it is not known how far
 * creation got: the failure tests stop at `CREATE DATABASE`, `CREATE USER`,
 * `GRANT` or the migrations, and a strict `DROP` would turn "nothing to clean
 * up" into a teardown error that hides the assertion the test was making. The
 * same reasoning as `dropAccount()`'s `DROP USER IF EXISTS` and
 * `dropAllTables()`'s `DROP TABLE IF EXISTS`.
 *
 * ## What it cannot reach
 *
 * A production tenant database. Those are named `ots_t_<id>` with no `_testing`
 * suffix (the suffix comes from `OTS_TENANT_DATABASE_SUFFIX`, honoured in the
 * testing environment only), so the name pattern refuses them — and so does
 * the environment check before it. `ots_landlord`, `ots_testing`, `mysql` and
 * every other name on the server are refused for the same reason.
 *
 * ## Where it runs
 *
 * On the provisioning connection, the same account that ran `CREATE DATABASE`,
 * because dropping a database is operator work and does not depend on a tenant
 * being current or on the tenant's own account still existing — teardown drops
 * that account first.
 *
 * It lives in `OpenTibbStack\Core\Database` because that is the one place the
 * static analysis allows `Connection::statement()`, and because a database name
 * is an identifier, which MySQL never accepts as a bound parameter (AGENTS.md
 * rule 21). It is a class of its own rather than a method on
 * `TenantDatabaseProvisioner` so that no test-only branch enters the production
 * creation path.
 *
 * Internal (decision 0014 section 3).
 */
final class TestTenantDatabaseTeardown
{
    /**
     * The database names this class will drop, and the shape that authorises
     * the drop.
     *
     * `\A` and `\z` with the `D` modifier rather than `^` and `$`, because a
     * plain `$` matches before a trailing newline and would accept
     * `"ots_t_1_testing\n"`. Forty digits at most, which keeps the whole name
     * inside the 64 characters MySQL allows for an identifier.
     */
    private const string NAME_PATTERN = '/\Aots_t_\d{1,40}_testing\z/D';

    /**
     * @param  Closure(): DatabaseManager  $databaseManager
     */
    public function __construct(
        private readonly Closure $databaseManager,
        private readonly ProvisioningConnection $connection,
        private readonly StatementPolicy $policy,
        private readonly string $environment,
    ) {}

    /**
     * Drop one throwaway tenant database.
     *
     * @throws RuntimeException When this is not the testing environment, or the
     *                          name is not a throwaway tenant database name. No
     *                          SQL is built in either case.
     */
    public function dropTestTenantDatabase(string $database): void
    {
        $this->assertTestingEnvironment($database);
        $this->assertThrowawayDatabaseName($database);

        // One statement. The name has passed NAME_PATTERN above, so the only
        // characters it can carry are lowercase letters, digits and
        // underscores; nothing here is a value and nothing here is unvalidated.
        $statement = sprintf('DROP DATABASE IF EXISTS `%s`', $database);

        $connection = ($this->databaseManager)()->connection($this->connection->prepare());

        $this->policy->bypass(
            BypassKey::forTestTenantDatabaseTeardown(),
            static function () use ($connection, $statement): void {
                $connection->statement($statement);
            },
        );
    }

    /**
     * @throws RuntimeException
     */
    private function assertTestingEnvironment(string $database): void
    {
        if ($this->environment !== 'testing') {
            throw new RuntimeException(sprintf(
                'Refusing to drop database [%s]: the environment is [%s], not testing. Dropping a tenant '
                .'database is a test-harness step and exists nowhere else (%s).',
                $database,
                $this->environment,
                BypassPurpose::TestTenantDatabaseTeardown->value,
            ));
        }
    }

    /**
     * @throws RuntimeException
     */
    private function assertThrowawayDatabaseName(string $database): void
    {
        if (preg_match(self::NAME_PATTERN, $database) !== 1) {
            throw new RuntimeException(sprintf(
                'Refusing to drop database [%s]: it is not a throwaway tenant database name. Only a name of the '
                .'form ots_t_<digits>_testing is dropped, so a production tenant database, the landlord '
                .'database and every other schema on the server are unreachable here.',
                $database,
            ));
        }
    }
}
