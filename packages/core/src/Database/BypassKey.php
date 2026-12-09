<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Database;

use OpenTibbStack\Core\Enums\BypassPurpose;

/**
 * The token StatementPolicy::bypass() takes, naming why a protected table is
 * being written to and, through its purpose, exactly which verbs that permits.
 *
 * There is one named constructor per purpose and no public general one, so a
 * caller cannot assemble a purpose of its own. That is friction, not security:
 * the real guard is that only three classes in the repository may name this type
 * at all, which skeleton/tests/Architecture/BypassAllowlistTest.php asserts by
 * scanning the source. Whoever adds a fourth has to change that test, which puts
 * the question in front of a reviewer.
 *
 * A key is never an off-switch. UPDATE, DELETE, REPLACE and TRUNCATE on a
 * protected table stay refused under every purpose, and so do multi-statement
 * strings, upserts, dynamic SQL and dropping a schema. Dropping a database is
 * refused under every purpose but TestTenantDatabaseTeardown, and under that
 * one only in the testing environment, for one statement shape naming one
 * database name pattern. See StatementPolicy.
 */
final readonly class BypassKey
{
    private function __construct(public BypassPurpose $purpose) {}

    /**
     * For OpenTibbStack\Core\Console\LandlordMigrations, which runs every
     * landlord migration. The migration that creates the audit table names it,
     * so even creating it is a statement about a protected table.
     */
    public static function forLandlordMigrations(): self
    {
        return new self(BypassPurpose::LandlordMigrations);
    }

    /**
     * For the test harness that rebuilds a test database between tests, which
     * drops every table it can reach.
     */
    public static function forTestDatabaseRefresh(): self
    {
        return new self(BypassPurpose::TestDatabaseRefresh);
    }

    /**
     * For OpenTibbStack\Core\Database\TestTenantDatabaseTeardown, which drops a
     * throwaway tenant database a test created (task T9b). The only purpose
     * under which `DROP DATABASE` is not refused, and then only in the testing
     * environment, for one statement shape naming one name pattern.
     */
    public static function forTestTenantDatabaseTeardown(): self
    {
        return new self(BypassPurpose::TestTenantDatabaseTeardown);
    }
}
