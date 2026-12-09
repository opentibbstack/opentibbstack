<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Enums;

/**
 * The reasons the statement policy can be asked to widen what a protected
 * table accepts, and exactly how far each one widens it.
 *
 * A protected table normally accepts a plain SELECT and a plain INSERT and
 * nothing else (AGENTS.md rule 20). Three jobs cannot work under that rule and
 * are not attacks: a migration has to create, alter and sometimes drop the
 * table, a test run has to drop it between tests, and a test run has to drop
 * the throwaway tenant databases it created. Each gets a purpose here with its
 * own verb allow-list, so widening is never "the policy is off" — it is "these
 * verbs, for this one job".
 *
 * Two things hold whatever a purpose says, enforced in StatementPolicy rather
 * than here so no new purpose can loosen them:
 *
 *  - UPDATE, DELETE, REPLACE and TRUNCATE on a protected table are refused
 *    under every purpose. Nothing legitimate needs them, and they are exactly
 *    what tampering looks like.
 *  - Multi-statement strings, upserts and dynamic SQL stay refused under every
 *    purpose, as does `DROP SCHEMA`. `DROP DATABASE` is refused under every
 *    purpose but TestTenantDatabaseTeardown below, and under that one only in
 *    the testing environment, for one statement shape, naming one database
 *    name pattern. See StatementPolicy.
 *
 * The holder of a purpose is a BypassKey, and only three classes in the whole
 * repository may name one: skeleton/tests/Architecture/BypassAllowlistTest.php
 * fails if that changes.
 */
enum BypassPurpose: string
{
    /**
     * Running the landlord migrations.
     *
     * The migration that creates the audit table names it, so even the CREATE
     * mentions a protected table. ALTER and RENAME are here because a later
     * migration adds a column or renames the table; DROP is here because the
     * rollback command, which runs in local and testing only, drops it again.
     */
    case LandlordMigrations = 'landlord-migrations';

    /**
     * Rebuilding a test database between tests.
     *
     * The test harness drops every table and migrates from scratch. It needs
     * DROP and nothing else: the migrating half runs under
     * LandlordMigrations above.
     */
    case TestDatabaseRefresh = 'test-database-refresh';

    /**
     * Dropping a throwaway tenant database a test created (task T9b, accepted
     * proposal 0002).
     *
     * The one purpose under which `DROP DATABASE` is not refused, and the
     * narrowest purpose here. StatementPolicy permits it only when the
     * environment is exactly `testing`, the statement carries no second
     * statement, and the whole statement is
     * `DROP DATABASE IF EXISTS ` + a backtick-quoted name matching
     * `ots_t_<digits>_testing`. `DROP SCHEMA` stays refused. The only code that
     * may hold a key for this is
     * OpenTibbStack\Core\Database\TestTenantDatabaseTeardown.
     *
     * Its verb list is **empty**, and that is not an oversight. The statement
     * this purpose exists for names no table at all, so it never reaches the
     * per-table checks; a protected table has no business being named inside
     * the window. An empty list means this purpose widens nothing about a
     * protected table — not even DROP, which would otherwise make the audit
     * table droppable for as long as the window is open.
     */
    case TestTenantDatabaseTeardown = 'test-tenant-database-teardown';

    /**
     * The verbs this purpose permits on a protected table.
     *
     * SELECT is on the two migration-shaped lists because reading a protected
     * table is permitted anyway; leaving it off would make a bypassed block
     * narrower than no bypass at all. TestTenantDatabaseTeardown is the
     * exception: its window holds one statement, which names no table, so it
     * permits nothing here at all.
     *
     * @return list<StatementVerb>
     */
    public function allowedVerbs(): array
    {
        return match ($this) {
            self::LandlordMigrations => [
                StatementVerb::Select,
                StatementVerb::Insert,
                StatementVerb::Create,
                StatementVerb::Alter,
                StatementVerb::Rename,
                StatementVerb::Drop,
            ],
            self::TestDatabaseRefresh => [
                StatementVerb::Select,
                StatementVerb::Drop,
            ],
            self::TestTenantDatabaseTeardown => [],
        };
    }
}
