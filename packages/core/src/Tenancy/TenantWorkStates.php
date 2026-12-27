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
 * What a tenant's state permits: background work (task T9) and writes (task
 * T10). Phase 1 deliverables 6 and 7.
 *
 * This is the **one** place that answers either question. Two callers need the
 * first and they must never disagree:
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
 * ## Which states permit a write (task T10)
 *
 * `active`, and nothing else. Decision 0008's rule for coders — "`read-only` is
 * enforced on the server for every write path, not only in the UI" — is enforced
 * by {@see TenantWriteGate}, which asks {@see permitsWrites()} about every
 * statement on the tenant connection.
 *
 * The two questions have different answers on purpose, and read-only is where
 * they differ: background work still runs for a read-only practice, because the
 * work that keeps its records readable has to keep running, and the write that
 * work then attempts is what gets refused. `suspended` and `exited` refuse both.
 *
 * Why `suspended` refuses writes as well, when a suspended tenant is already
 * unreachable from a request and from the queue: a path that forgets the check
 * must still be refused. `--tenant` on a per-tenant command selects a tenant
 * whatever its state (see {@see TenantSelection}), a job dispatched before a
 * suspension runs after it, and Phase 5 adds procedural pages. The one write a
 * non-active tenant still needs — its schema migration, which is also how a
 * tenant is created while its row is still `suspended` — goes through the
 * maintenance window in `TenantWriteGate` and through nothing else.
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
     * Whether a tenant in this state may be written to at all (task T10).
     *
     * Asked about every statement on the tenant connection, so it answers for
     * every write path at once rather than once per path.
     */
    public static function permitsWrites(TenantState $state): bool
    {
        return match ($state) {
            TenantState::Active => true,
            TenantState::ReadOnly, TenantState::Suspended, TenantState::Exited => false,
        };
    }

    /**
     * Whether a tenant in this state serves an HTTP request at all (task T10,
     * Phase 2 deliverable 3).
     *
     * `active` and `read-only` are served; `suspended` and `exited` are not.
     * This is the same question {@see ResolveTenant::refusalForState()} answers
     * in the global host gate — and that method stays as it is, because it
     * answers more than this one does: it also decides *which* refusal a
     * non-serving state gets, the 503 notice page for `suspended` and the
     * neutral not-found page for `exited` (decision 0008). What it cannot do is
     * be asked as a predicate, which is what the handoff needs
     * (`Identity\HandoffAdmission`): a token is issued on a central host, where
     * no practice is current and the gate has nothing to say about one.
     *
     * The two are pinned equal by `skeleton/tests/Feature/TenantStateMatrixTest.php`
     * rather than left to agree by inspection, in the shape
     * `TenantSelectionTest` already pins {@see permitsBackgroundWork()} against
     * the queue gate.
     *
     * Note that this is **not** the same answer as {@see permitsWrites()}: a
     * `read-only` practice serves every request and refuses the writes, which is
     * {@see TenantWriteGate}'s half of decision 0008.
     */
    public static function permitsRequests(TenantState $state): bool
    {
        return match ($state) {
            TenantState::Active, TenantState::ReadOnly => true,
            TenantState::Suspended, TenantState::Exited => false,
        };
    }

    /**
     * Every state that permits a write, in the order `TenantState` declares
     * them.
     *
     * Derived from {@see permitsWrites()} for the same reason {@see permitted()}
     * is derived from {@see permitsBackgroundWork()}: a fifth state added to the
     * enum has to be classified here before this returns anything about it.
     *
     * @return list<TenantState>
     */
    public static function writable(): array
    {
        return array_values(array_filter(
            TenantState::cases(),
            static fn (TenantState $state): bool => self::permitsWrites($state),
        ));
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
