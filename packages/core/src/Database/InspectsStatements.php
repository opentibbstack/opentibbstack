<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Database;

/**
 * Something that gets a look at every statement before it reaches the database.
 *
 * {@see StatementGuard} attaches one callback per connection and runs every
 * registered inspector inside it, in registration order. Two inspectors exist:
 *
 *  - {@see StatementPolicy}, which keeps the audit log append-only (AGENTS.md
 *    rule 20) and is attached first, so nothing T10 added can widen what it
 *    refuses;
 *  - `OpenTibbStack\Core\Tenancy\TenantWriteGate`, which refuses a write to a
 *    tenant whose state does not permit one (decision 0008, task T10).
 *
 * An inspector refuses by throwing. Returning is permission, so an inspector
 * that cannot reach a decision must throw rather than fall through — the one
 * direction in which a bug here is safe.
 *
 * Internal (decision 0014 section 3). It is deliberately **not** in
 * `OpenTibbStack\Core\Contracts`, which is published surface: this is the seam
 * between the guard and the two inspectors core ships, it has no consumer
 * outside core, and a published interface would be a versioned contract
 * (AGENTS.md section 10) for an internal arrangement.
 */
interface InspectsStatements
{
    /**
     * Let this statement through, or throw.
     *
     * @param  string  $connection  The connection's name, which is how an
     *                              inspector tells the landlord side from a
     *                              tenant's own database without naming a
     *                              database (AGENTS.md rule 5).
     * @param  string  $sql  The statement, as the caller wrote it.
     */
    public function inspect(string $connection, string $sql): void;
}
