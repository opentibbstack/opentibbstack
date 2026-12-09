<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

/**
 * What happened to one tenant in a {@see TenantIteration} run (Phase 1
 * deliverable 6, task T9).
 *
 * One of these per tenant the run reached, in the order it reached them, so a
 * caller can print a table and decide an exit code without catching anything
 * itself.
 *
 * ## What it carries, and what it must never carry
 *
 * The tenant's id and its subdomain, and nothing else that identifies it. Never
 * the practice name (decision 0015), never the database name or the MySQL
 * account, and never the driver's message: a `QueryException` carries the
 * statement and its bindings, which can hold personal or clinical data
 * (`AGENTS.md` rules 11 and 12). {@see $failure} is the exception's class name
 * alone, which is enough to tell a caller what kind of thing went wrong while
 * the message itself goes to the application log through `report()`.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class TenantIterationResult
{
    /**
     * The work ran and did not throw.
     */
    public const string OUTCOME_DONE = 'done';

    /**
     * The work threw. The exception was reported; the run carried on unless the
     * caller asked it not to.
     */
    public const string OUTCOME_FAILED = 'failed';

    /**
     * The tenant row was gone between selecting the ids and loading it. Not a
     * failure of anything the run did, and not a state to invent.
     */
    public const string OUTCOME_GONE = 'gone';

    /**
     * @param  string  $outcome  One of the OUTCOME_* constants.
     * @param  string|null  $failure  The exception's class name, or null.
     */
    public function __construct(
        public int $id,
        public string $subdomain,
        public string $outcome,
        public ?string $failure = null,
    ) {}

    public function failed(): bool
    {
        return $this->outcome === self::OUTCOME_FAILED;
    }
}
