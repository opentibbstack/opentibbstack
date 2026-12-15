<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Connection;
use PDO;

/**
 * Whether the transaction a test opened on the landlord connection is still
 * the transaction it opened (task P2-T0c).
 *
 * Tests\Support\RollsBackLandlordRows isolates a test by opening a transaction
 * and rolling it back. Two things silently defeat that, and both leave the
 * suite green while writing committed rows into the shared test database:
 *
 *  - **A DDL statement.** MySQL commits the open transaction implicitly before
 *    it runs. Measured on MySQL 8.4 for this task: after a `CREATE TABLE`,
 *    `Connection::transactionLevel()` still reports 1 — Laravel's counter is
 *    client-side and does not know — but `PDO::inTransaction()` reports false,
 *    because mysqlnd reads the server's status flag. `rollBack()` then returns
 *    without throwing and the rows written before the DDL are committed.
 *  - **A purge or a reconnect.** `DB::purge()` throws the PDO away. Measured:
 *    `transactionLevel()` drops to 0, `PDO::inTransaction()` is false, and the
 *    PDO object identity changes.
 *
 * So all three signals are read. Any one of them disagreeing means the test's
 * isolation was gone before its teardown, and the test is failed rather than
 * quietly rolled back over nothing.
 */
final class OpenLandlordTransaction
{
    /**
     * Whether the connection still holds exactly the transaction identified by
     * the given PDO object id.
     */
    public static function isStillOpen(Connection $connection, ?int $pdoObjectId): bool
    {
        if ($pdoObjectId === null) {
            return false;
        }

        $pdo = $connection->getRawPdo();

        if (! $pdo instanceof PDO) {
            return false;
        }

        return spl_object_id($pdo) === $pdoObjectId
            && $connection->transactionLevel() === 1
            && $pdo->inTransaction();
    }

    /**
     * The three signals, for a failure message.
     *
     * Names only — no row, no value and no statement text, so nothing a test
     * wrote can reach the failure output (AGENTS.md rule 11).
     */
    public static function describe(Connection $connection, ?int $pdoObjectId): string
    {
        $pdo = $connection->getRawPdo();

        return sprintf(
            'transaction level [%d], PDO in transaction [%s], connection %s',
            $connection->transactionLevel(),
            $pdo instanceof PDO && $pdo->inTransaction() ? 'yes' : 'no',
            match (true) {
                ! $pdo instanceof PDO => 'closed',
                $pdoObjectId === null => 'never recorded',
                spl_object_id($pdo) === $pdoObjectId => 'unchanged',
                default => 'replaced',
            },
        );
    }
}
