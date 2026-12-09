<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use OpenTibbStack\Core\Enums\TenantState;

/**
 * Whether background work may run for a tenant in a given state (Phase 1
 * deliverables 6 and 7, task T9).
 *
 * This is the **one** place that answers that question. Two callers need it and
 * they must never disagree:
 *
 *  - {@see TenantSelection}, which picks the tenants a scheduled or operator run
 *    covers, takes its default states from here;
 *  - the queue gate, which refuses a queued job at run time, asks here.
 *
 * A state that let a scheduled run touch a practice but let a queued job be
 * refused for it, or the reverse, would be a platform where the same work
 * succeeds or fails depending on how it was started. So neither caller holds its
 * own list, and `skeleton/tests/Feature/TenantSelectionTest.php` pins the two
 * equal.
 *
 * ## Why these two states
 *
 * MASTERPLAN Phase 1 deliverable 7 describes the four states, and its acceptance
 * check says "In `suspended`, login, API and scheduled jobs are all refused".
 *
 *  - `active`: normal use.
 *  - `read-only`: permitted. Decision 0008 refuses every state-changing
 *    *request* in this state, and a practice that can still read its records
 *    needs the work that keeps those records readable to keep running. Refusing
 *    the write a job then attempts is the read-only write gate, which is task
 *    T10's for every write path; a second read-only gate in the queue alone is
 *    exactly the local decision this class exists to avoid.
 *  - `suspended`: refused. It is a notice page with no background jobs, and
 *    `CreateTenant` also holds a tenant suspended for the whole of its work, so
 *    this is what keeps work out of a database that is being built right now.
 *  - `exited`: refused. No access except the platform admin's exit tools
 *    (decision 0008).
 *
 * ## Why not a method on the enum
 *
 * `TenantState` carries no behaviour on purpose — its own docblock says so,
 * because deciding what a state permits is enforcement and belongs with the code
 * that enforces it, in one place per write path. This class is that place for
 * background work, in the same shape `StatementPolicy` holds the rules for
 * statements rather than hanging them off `StatementVerb`.
 *
 * Internal (decision 0014 section 3). The open item for publishing the
 * tenant-iteration surface in Phase 6 covers this class with it.
 */
final class TenantWorkStates
{
    private function __construct() {}

    /**
     * Whether a tenant in this state may have background work run for it.
     */
    public static function permitsBackgroundWork(TenantState $state): bool
    {
        return match ($state) {
            TenantState::Active, TenantState::ReadOnly => true,
            TenantState::Suspended, TenantState::Exited => false,
        };
    }

    /**
     * Every state that permits background work, in the order `TenantState`
     * declares them.
     *
     * Derived from {@see permitsBackgroundWork()} rather than written out again,
     * so a change to one cannot leave the other behind, and so a fifth state
     * added to the enum has to be classified here before this returns anything
     * about it.
     *
     * @return list<TenantState>
     */
    public static function permitted(): array
    {
        return array_values(array_filter(
            TenantState::cases(),
            static fn (TenantState $state): bool => self::permitsBackgroundWork($state),
        ));
    }
}
