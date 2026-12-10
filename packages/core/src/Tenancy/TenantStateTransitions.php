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
 * Which state a tenant may move to from the state it is in, and when that move
 * needs the tenant's schema brought up to date first (decision 0008, Phase 1
 * deliverables 7 and 8, task T11).
 *
 * This is the **one** place that answers either question, in the same shape
 * {@see TenantWorkStates} holds what a state permits and `StatementPolicy` holds
 * the rules for statements rather than hanging them off `StatementVerb`. A
 * second list would be a second answer, and the state of a practice is not
 * something two pieces of code may disagree about.
 *
 * ## What decision 0008 says, and what it does not
 *
 * Decision 0008 names three moves and no more:
 *
 *  - `active` to `read-only`, then `read-only` to `suspended`. That is the
 *    non-payment path: "the platform admin moves the tenant to read-only first,
 *    then to suspended", because "read-only before offline avoids cutting a
 *    practice off from patient records without warning".
 *  - `read-only` to `exited`. That is the exit path: "lock the tenant read-only,
 *    then hand over an encrypted archive".
 *
 * It describes **no way back**, and no move out of `exited`. The three moves
 * back — `read-only` to `active`, `suspended` to `read-only` and `suspended` to
 * `active` — are a **task T11 build choice**, recorded here and in
 * `skeleton/README.md`, in the same way task T3a recorded `ots:migrate-tenants`'s
 * default states where decision 0008 was silent. A practice that pays stops
 * being in arrears, and `CreateTenant` already flips a tenant from `suspended`
 * to `active` at the end of creation — its own step 8 points at this task for
 * the case where that flip is the one thing a creation did not finish. A
 * MASTERPLAN open item hands ratification of the set to Max before the Phase 5
 * platform-admin screens put these moves in front of an operator.
 *
 * Every move **out of `exited`** is refused. Decision 0008 gives an exited
 * practice "no access except the platform admin's exit tools" and says nothing
 * about re-entry, so there is nothing here to implement and this fails closed.
 *
 * ## What the set does and does not guarantee
 *
 * It **fixes the order the states are passed through**: a tenant reaches
 * `suspended` or `exited` from `read-only` and from nowhere else, so the state
 * that lets a practice still read its own records is always on the way down.
 *
 * It does **not** limit how quickly an operator passes through that order. Two
 * commands in a row move a practice from `active` to `suspended` within seconds,
 * and nothing here prevents that. Whether a platform admin should be able to do
 * that at all is a question for the Phase 5 screens, not a property of this
 * class.
 *
 * ## Which moves need the schema first
 *
 * One derived predicate, {@see requiresSchemaUpToDate()}, and no hand-written
 * list of states. A tenant whose state does not permit background work is not
 * selected by `ots:migrate-tenants` by default, so it can be behind on schema;
 * moving it into a state that does permit work is the moment that matters, and
 * it is the only moment that matters. Going the other way — `active` to
 * `read-only` — must **not** migrate: that tenant is still serving requests, and
 * running DDL on a live practice's database as a side effect of restricting its
 * writes is not something an operator asked for.
 *
 * Internal (decision 0014 section 3).
 */
final class TenantStateTransitions
{
    private function __construct() {}

    /**
     * The states a tenant in this state may be moved to.
     *
     * A `match` on the enum rather than a lookup table, so a fifth state added
     * to `TenantState` fails here — at the place that has to classify it —
     * rather than defaulting to "no moves" or "any move".
     *
     * The same state never appears in its own list: asking for the state a
     * tenant is already in is not a transition, and {@see permits()} is not the
     * method that answers it. See {@see ChangeTenantState}.
     *
     * @return list<TenantState>
     */
    public static function targetsFrom(TenantState $from): array
    {
        return match ($from) {
            // Decision 0008: read-only first, on the way to anywhere else.
            TenantState::Active => [TenantState::ReadOnly],

            // Decision 0008 for suspended and exited; active is the build
            // choice that undoes a restriction.
            TenantState::ReadOnly => [
                TenantState::Active,
                TenantState::Suspended,
                TenantState::Exited,
            ],

            // The resume moves, both of which bring the schema up to date
            // first. Read-only is the cautious one and active is what a
            // creation that stopped at its last step needs.
            TenantState::Suspended => [
                TenantState::ReadOnly,
                TenantState::Active,
            ],

            // No access except the platform admin's exit tools, and decision
            // 0008 describes no re-entry.
            TenantState::Exited => [],
        };
    }

    /**
     * Whether a tenant may be moved from one state to another.
     *
     * False for a move from a state to itself. That is not a refusal — there is
     * simply nothing to move — and the caller answers it before asking this.
     */
    public static function permits(TenantState $from, TenantState $to): bool
    {
        return in_array($to, self::targetsFrom($from), true);
    }

    /**
     * Whether this move needs the tenant's schema brought up to date before the
     * state is written.
     *
     * The whole rule, derived rather than listed: the tenant is leaving a state
     * that admits no work for one that does. {@see TenantWorkStates} is the one
     * place that classifies a state, and this reads it twice rather than naming
     * a state at all — so a fifth state is classified there once and this
     * answers for it.
     *
     * `permitsBackgroundWork()` is true for exactly the two states
     * `ResolveTenant` serves, so the one predicate covers both ways work is
     * admitted: a request and a queued or scheduled job.
     */
    public static function requiresSchemaUpToDate(TenantState $from, TenantState $to): bool
    {
        return ! TenantWorkStates::permitsBackgroundWork($from)
            && TenantWorkStates::permitsBackgroundWork($to);
    }
}
