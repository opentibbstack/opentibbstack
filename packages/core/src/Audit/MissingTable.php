<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Audit;

use Illuminate\Database\QueryException;

/**
 * Reads one specific database failure: "that table does not exist" (task
 * T-A2).
 *
 * It exists for a single caller, `AuditLog::writeTolerantly()`, and therefore
 * for a single situation: `ots:migrate-landlord` running against a landlord
 * database whose migration folder has no audit table in it yet. That command
 * cannot insist on writing an audit entry into a table its own run is supposed
 * to create, so it tolerates this one failure and warns.
 *
 * The test is deliberately narrow — SQLSTATE `42S02` *and* MySQL error 1146 —
 * because every other database failure on an audit write is the thing
 * AGENTS.md rule 18 is about and must reach the caller. A lost connection, a
 * refused grant, a column that does not match, a disk that is full: each of
 * those means an audited action may have happened with nothing recorded, and
 * each of them is a louder problem than the one being tolerated here.
 *
 * Checking the driver code as well as the SQLSTATE is not redundancy for its
 * own sake. SQLSTATE `42S02` is "base table or view not found", which MySQL
 * also reports for 1051 (unknown table) and 1109 (unknown table in the
 * statement); 1146 is the one that means the table named by an `INSERT` is not
 * there.
 */
final readonly class MissingTable
{
    /**
     * MySQL's "Table '...' doesn't exist".
     */
    public const int MYSQL_ERROR = 1146;

    /**
     * ANSI SQLSTATE "base table or view not found".
     */
    public const string SQLSTATE = '42S02';

    public static function caused(QueryException $exception): bool
    {
        if ((string) $exception->getCode() !== self::SQLSTATE) {
            return false;
        }

        $driverCode = $exception->errorInfo[1] ?? null;

        return is_int($driverCode) && $driverCode === self::MYSQL_ERROR;
    }
}
