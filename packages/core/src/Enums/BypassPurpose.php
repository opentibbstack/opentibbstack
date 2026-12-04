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
 * nothing else (AGENTS.md rule 20). Two jobs cannot work under that rule and
 * are not attacks: a migration has to create, alter and sometimes drop the
 * table, and a test run has to drop it between tests. Each gets a purpose here
 * with its own verb allow-list, so widening is never "the policy is off" — it
 * is "these verbs, for this one job".
 *
 * Two things hold whatever a purpose says, enforced in StatementPolicy rather
 * than here so no new purpose can loosen them:
 *
 *  - UPDATE, DELETE, REPLACE and TRUNCATE on a protected table are refused
 *    under every purpose. Nothing legitimate needs them, and they are exactly
 *    what tampering looks like.
 *  - Multi-statement strings, upserts, dynamic SQL and `DROP DATABASE` stay
 *    refused under every purpose.
 *
 * The holder of a purpose is a BypassKey, and only two classes in the whole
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
     * The verbs this purpose permits on a protected table.
     *
     * SELECT is on every list because reading a protected table is permitted
     * anyway; leaving it off would make a bypassed block narrower than no
     * bypass at all.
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
        };
    }
}
