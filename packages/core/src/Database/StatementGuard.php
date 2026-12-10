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
use OpenTibbStack\Core\Exceptions\TenantWriteRefused;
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
 *
 * ## Two inspectors, one callback (task T10)
 *
 * StatementPolicy is no longer the only thing in front of a statement. The
 * tenant write gate refuses a write to a tenant whose state does not permit one
 * (decision 0008), and it needs to see exactly the same statements, on exactly
 * the same connections, at exactly the same moment. So it is registered as a
 * second {@see InspectsStatements} and runs inside this one callback rather than
 * registering a second `beforeExecuting` of its own: one attachment to remember,
 * one WeakMap, one sweep, one place where the order is visible.
 *
 * The policy keeps running first and keeps being called directly rather than
 * through the interface. Nothing about the append-only rule depends on an
 * inspector list that a later change could reorder or forget to populate.
 */
final class StatementGuard
{
    /**
     * @var WeakMap<Connection, true>
     */
    private WeakMap $attached;

    /**
     * Inspectors that run after the policy, in registration order.
     *
     * @var list<InspectsStatements>
     */
    private array $inspectors = [];

    public function __construct(private readonly StatementPolicy $policy)
    {
        $this->attached = new WeakMap;
    }

    /**
     * Add an inspector to every connection, including the ones already
     * attached.
     *
     * The inspector list is read inside the callback rather than captured by
     * it, so an inspector registered after a connection was attached still sees
     * that connection's statements. That matters because the tenancy provider
     * boots after the core provider has already swept the resolved connections.
     */
    public function inspectWith(InspectsStatements $inspector): void
    {
        $this->inspectors[] = $inspector;
    }

    public function attach(Connection $connection): void
    {
        if (isset($this->attached[$connection])) {
            return;
        }

        $this->attached[$connection] = true;

        $policy = $this->policy;
        $guard = $this;

        $connection->beforeExecuting(
            /**
             * @param  array<array-key, mixed>  $bindings
             */
            static function (string $query, array $bindings, Connection $connection) use ($policy, $guard): void {
                $name = (string) $connection->getName();

                try {
                    $policy->guard($name, $query);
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

                try {
                    $guard->inspect($name, $query);
                } catch (TenantWriteRefused $refusal) {
                    // Logged for the same reason, and with the same restraint:
                    // the tenant's id and the verb, never the statement and
                    // never the practice name (rule 11, decision 0015). The
                    // audit entry is the gate's own, written once per unit of
                    // work; this line is written per refusal.
                    Log::warning('Write refused by the OTS tenant write gate.', [
                        'connection' => $refusal->connection,
                        'tenant_id' => $refusal->tenantId,
                        'state' => $refusal->state?->value,
                        'verb' => $refusal->verb->value,
                    ]);

                    throw $refusal;
                }
            },
        );
    }

    /**
     * Run every registered inspector over one statement.
     *
     * Public because the attached callback is static — it holds no connection
     * and no policy of its own, so it cannot keep a connection alive — and a
     * static closure cannot reach a private method.
     */
    public function inspect(string $connection, string $sql): void
    {
        foreach ($this->inspectors as $inspector) {
            $inspector->inspect($connection, $sql);
        }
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
