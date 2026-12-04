<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Audit\MissingTable;

/*
 * The one database failure an audit write may tolerate (task T-A2).
 *
 * `ots:migrate-landlord` may be the very run that creates the audit table, so
 * it tolerates "that table does not exist" and warns. Every other failure means
 * a change may have happened with nothing recording it, which is what AGENTS.md
 * rule 18 forbids, so the test here is deliberately narrow: SQLSTATE 42S02 and
 * MySQL error 1146 together, nothing else.
 *
 * The exceptions are built by hand rather than provoked from a database,
 * because the pairs that matter — a 42S02 that is not 1146, a 1146 reported
 * under another SQLSTATE — are pairs MySQL does not produce on demand.
 * AuditLogTolerantWriteTest proves the real database failure end to end.
 */

/**
 * A QueryException as the driver builds one: the SQLSTATE on the exception, the
 * driver's own error number in errorInfo.
 */
function driverFailure(string $sqlState, ?int $driverCode): QueryException
{
    $pdo = new class($sqlState, $driverCode) extends PDOException
    {
        public function __construct(string $sqlState, ?int $driverCode)
        {
            parent::__construct('driver said no');

            $this->code = $sqlState;
            $this->errorInfo = $driverCode === null ? [$sqlState] : [$sqlState, $driverCode, 'driver said no'];
        }
    };

    return new QueryException('landlord', 'insert into `landlord_audit` (`action`) values (?)', ['x'], $pdo);
}

it('tolerates a missing table', function (): void {
    expect(MissingTable::caused(driverFailure(MissingTable::SQLSTATE, MissingTable::MYSQL_ERROR)))->toBeTrue();
});

it('tolerates nothing else', function (string $label, string $sqlState, ?int $driverCode): void {
    expect(MissingTable::caused(driverFailure($sqlState, $driverCode)))->toBeFalse();
})->with([
    // 42S02 covers more than one MySQL error. 1051 is "unknown table" from a
    // DROP and 1109 is "unknown table in the statement"; neither is an INSERT
    // against a table that is not there.
    ['unknown table on a drop', '42S02', 1051],
    ['unknown table in the statement', '42S02', 1109],
    ['the right error under the wrong SQLSTATE', '42000', 1146],
    ['an unknown column', '42S22', 1054],
    ['access denied', '42000', 1142],
    ['a lost connection', 'HY000', 2006],
    ['no driver code at all', '42S02', null],
]);
