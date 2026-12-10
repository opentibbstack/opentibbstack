<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Enums;

/**
 * Why a tenant's state was not changed (Phase 1 deliverables 7 and 8,
 * task T11).
 *
 * One vocabulary, used by three things that have to agree: the exception
 * (`OpenTibbStack\Core\Exceptions\TenantStateChangeRefused`), the audit entry's
 * context, and the tests, which assert the reason rather than a message. A
 * message can be reworded; a case cannot change without a proposal.
 *
 * Every case means **the tenant's state is what it was**. There is no case for
 * a partial change, because there is no partial change to have: the state and
 * its audit entry are written in one landlord transaction, so either both
 * landed or neither did.
 *
 * The one case that is not a failure is {@see SameState}: the tenant is already
 * in the state that was asked for, so there is nothing to change and nothing to
 * audit, and the command says so and succeeds. It belongs here because it is one
 * of the answers to "why is the state unchanged", which is the question this
 * enum exists to answer.
 *
 * There is no case for "another run holds the migration lock". That refusal
 * happens before the change is attempted at all, in the console command, with
 * the same printed message `ots:migrate-tenants` uses — so there is nothing to
 * record a reason for and no audit entry to put one in.
 *
 * What a case does **not** carry is the schema. A resume whose migration failed
 * is {@see MigrationFailed} and the schema change that migration had already
 * made is still in that one tenant database: MySQL does not roll back DDL, and
 * nothing here pretends otherwise.
 *
 * The backed values are what appears in an audit entry's context, so renaming
 * one changes recorded history. Published surface (decision 0014 section 2), so
 * that is a proposal.
 */
enum TenantStateChangeRefusal: string
{
    /**
     * The tenant is already in the state that was asked for.
     *
     * Not a failure. Nothing is written and nothing is audited, so re-running a
     * runbook step costs one landlord read.
     */
    case SameState = 'same_state';

    /**
     * The two states are not a transition this platform makes.
     *
     * Decision 0008 names `active` to `read-only`, `read-only` to `suspended`
     * and `read-only` to `exited`;
     * `OpenTibbStack\Core\Tenancy\TenantStateTransitions` holds those and the
     * resume moves beside them, and refuses everything else — including every
     * move out of `exited`, which decision 0008 does not describe.
     */
    case NotATransition = 'not_a_transition';

    /**
     * The migration lock could not be refreshed before the state was changed.
     *
     * One tenant is one unit of work, so there is no refresh point inside it: a
     * migration slower than the whole lock TTL loses the lock while it is still
     * running. The state is left alone rather than flipped by a run that can no
     * longer prove it was alone.
     */
    case LockLost = 'lock_lost';

    /**
     * The tenant's own MySQL account could not reach the tenant's own database,
     * so its schema could not be brought up to date.
     *
     * Reported separately from {@see MigrationFailed} because the two arrive as
     * the same exception type and could otherwise only be told apart by guessing
     * at a driver SQLSTATE. Nothing is created, dropped or repaired.
     */
    case Unreachable = 'unreachable';

    /**
     * A tenant migration failed, so the tenant was not moved into a state that
     * would serve requests with a schema that is behind.
     */
    case MigrationFailed = 'migration_failed';

    /**
     * The tenant row was gone by the time the change was written.
     */
    case TenantGone = 'tenant_gone';

    /**
     * The tenant's state had already been changed by something else between the
     * read that classified the transition and the write.
     *
     * The transition was decided from a state that is no longer the tenant's, so
     * deciding it again is the operator's call, not this run's.
     */
    case StateChangedUnderUs = 'state_changed_under_us';

    /**
     * A one-line explanation, for an operator reading a log or an audit entry.
     */
    public function describe(): string
    {
        return match ($this) {
            self::SameState => 'the tenant is already in that state',
            self::NotATransition => 'those two states are not a transition this platform makes',
            self::LockLost => 'the migration lock could not be refreshed before the state was changed',
            self::Unreachable => 'the tenant\'s database could not be reached with the tenant\'s own account',
            self::MigrationFailed => 'a tenant migration failed',
            self::TenantGone => 'the tenant row was gone by the time the change was written',
            self::StateChangedUnderUs => 'the tenant\'s state was changed by something else while this ran',
        };
    }
}
