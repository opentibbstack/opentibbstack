<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Log;
use OpenTibbStack\Core\Exceptions\StatementRefused;
use WeakMap;

/**
 * Puts StatementPolicy in front of every statement a connection runs.
 *
 * The hook is Connection::beforeExecuting(). Laravel runs those callbacks at
 * the top of Connection::run(), which every one of select(), insert(),
 * update(), delete(), statement(), affectingStatement() and unprepared() goes
 * through, before the query callback and outside the try block that turns a
 * failure into a QueryException. So a refusal here stops the statement before
 * the driver sees it, and reaches the caller as itself rather than wrapped as a
 * database error.
 *
 * Connections are attached from two directions, because neither alone is
 * enough:
 *
 *  - the ConnectionEstablished event, which covers every connection resolved
 *    from here on, including one re-established after a purge;
 *  - a sweep of the connections already resolved, for anything another service
 *    provider reached for while the application was still booting. That
 *    connection's event has already been and gone.
 *
 * Attaching twice would read every statement twice and log a refusal twice, so
 * the connections already attached are remembered in a WeakMap: keyed weakly,
 * so a purged connection is forgotten when it is collected instead of keeping
 * it alive for the life of the process.
 *
 * Reconnecting does not need a second attachment. Connection::reconnect()
 * replaces the PDO instance on the same Connection object, and the callbacks
 * live on the object.
 */
final class StatementGuard
{
    /**
     * @var WeakMap<Connection, true>
     */
    private WeakMap $attached;

    public function __construct(private readonly StatementPolicy $policy)
    {
        $this->attached = new WeakMap;
    }

    public function attach(Connection $connection): void
    {
        if (isset($this->attached[$connection])) {
            return;
        }

        $this->attached[$connection] = true;

        $policy = $this->policy;

        $connection->beforeExecuting(
            /**
             * @param  array<array-key, mixed>  $bindings
             */
            static function (string $query, array $bindings, Connection $connection) use ($policy): void {
                try {
                    $policy->guard((string) $connection->getName(), $query);
                } catch (StatementRefused $refusal) {
                    // A refused statement is a tamper attempt or a bug, and
                    // either way somebody has to be able to find out that it
                    // happened. The statement itself is not logged: its
                    // literals can hold personal or clinical data (rule 11).
                    // Phase 4 turns this into an audit entry; there is no
                    // audit log to write to yet.
                    Log::warning('Statement refused by the OTS statement policy.', [
                        'connection' => $refusal->connection,
                        'table' => $refusal->table,
                        'verb' => $refusal->verb->value,
                    ]);

                    throw $refusal;
                }
            },
        );
    }

    /**
     * Attach to every connection the manager has already resolved.
     */
    public function attachToResolved(DatabaseManager $manager): void
    {
        foreach ($manager->getConnections() as $connection) {
            $this->attach($connection);
        }
    }
}
