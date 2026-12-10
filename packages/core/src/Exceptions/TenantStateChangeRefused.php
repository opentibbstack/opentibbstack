<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Exceptions;

use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Enums\TenantStateChangeRefusal;
use RuntimeException;

/**
 * Thrown when a tenant's state was not changed (Phase 1 deliverables 7 and 8,
 * task T11).
 *
 * Decision 0008's rule for coders: "State changes need a reason and are audited
 * centrally." This is the refusal half of the command that makes them. Every one
 * of these means **the tenant's state is what it was**: the state and its audit
 * entry are written in one landlord transaction, so there is no partial change
 * to report.
 *
 * ## What it carries, and what it must never carry
 *
 * The tenant id, the state it was in, the state that was asked for, and the
 * {@see TenantStateChangeRefusal}. The state it was in is null in one case and
 * one only: the row was already gone when the run read it under the lock, so
 * there was never a state to report. That is the whole of it, deliberately:
 *
 *  - **no practice name.** Decision 0015 classifies `tenants.name` as encrypted
 *    data; a tenant is identified by `id` in anything a log file holds.
 *  - **no reason text.** The operator's reason is stored encrypted in the audit
 *    entry. An exception message reaches logs and error output (`AGENTS.md`
 *    rule 11).
 *  - **no database name, MySQL account or credential** (`AGENTS.md` rules 11
 *    and 12).
 *  - **no driver message and no previous exception.** A `QueryException` carries
 *    the statement and its bindings.
 *
 * One thing it says out loud, because an operator has to know it: when a resume
 * migration failed, whatever that migration had already done is still in that
 * one tenant database. MySQL does not roll back schema changes.
 *
 * Published surface: application code catches this (decision 0014 section 2).
 * The four properties and the reason enum are therefore versioned — changing
 * them needs a proposal (`AGENTS.md` section 10).
 */
final class TenantStateChangeRefused extends RuntimeException
{
    private function __construct(
        public readonly TenantStateChangeRefusal $reason,
        public readonly int $tenantId,
        public readonly ?TenantState $from,
        public readonly TenantState $to,
        string $message,
    ) {
        parent::__construct($message);
    }

    /**
     * The two states are not a transition this platform makes.
     */
    public static function notATransition(int $tenantId, TenantState $from, TenantState $to): self
    {
        return new self(
            reason: TenantStateChangeRefusal::NotATransition,
            tenantId: $tenantId,
            from: $from,
            to: $to,
            message: sprintf(
                'Refusing to move tenant [%d] from [%s] to [%s]: that is not a transition this platform makes. '
                .'Decision 0008 moves a practice through read-only rather than past it, and describes no move out '
                .'of exited. The state is unchanged.',
                $tenantId,
                $from->value,
                $to->value,
            ),
        );
    }

    /**
     * The tenant's database could not be reached, so its schema could not be
     * brought up to date before it would have started serving.
     */
    public static function unreachable(int $tenantId, TenantState $from, TenantState $to): self
    {
        return new self(
            reason: TenantStateChangeRefusal::Unreachable,
            tenantId: $tenantId,
            from: $from,
            to: $to,
            message: sprintf(
                'Refusing to move tenant [%d] from [%s] to [%s]: its own MySQL account could not reach its own '
                .'database, so its schema could not be brought up to date first. Nothing was created, dropped or '
                .'repaired, and the state is unchanged. See the application log.',
                $tenantId,
                $from->value,
                $to->value,
            ),
        );
    }

    /**
     * A tenant migration failed on the way into a state that serves requests.
     */
    public static function migrationFailed(int $tenantId, TenantState $from, TenantState $to): self
    {
        return new self(
            reason: TenantStateChangeRefusal::MigrationFailed,
            tenantId: $tenantId,
            from: $from,
            to: $to,
            message: sprintf(
                'A tenant migration failed for tenant [%d], so it was not moved from [%s] to [%s] behind a schema '
                .'that is out of date. MySQL does not roll back schema changes, so whatever that migration had '
                .'already done is still there, in that one database. The state is unchanged. See the application '
                .'log.',
                $tenantId,
                $from->value,
                $to->value,
            ),
        );
    }

    /**
     * The migration lock could not be refreshed before the flip.
     */
    public static function lockLost(int $tenantId, TenantState $from, TenantState $to): self
    {
        return new self(
            reason: TenantStateChangeRefusal::LockLost,
            tenantId: $tenantId,
            from: $from,
            to: $to,
            message: sprintf(
                'The migration lock could not be refreshed after tenant [%d] was migrated, so it was not moved '
                .'from [%s] to [%s] by a run that can no longer prove it was alone. The schema changes that '
                .'migration made are still there — MySQL does not roll back schema changes — and the state is '
                .'unchanged.',
                $tenantId,
                $from->value,
                $to->value,
            ),
        );
    }

    /**
     * The tenant row was already gone when the run read it under the lock, so
     * nothing at all was attempted.
     *
     * `from` is null here and only here: the run never learned which state the
     * tenant was in, and the state the caller's stale model claimed is not a
     * fact about the tenant.
     */
    public static function tenantGoneBeforeTheChange(int $tenantId, TenantState $to): self
    {
        return new self(
            reason: TenantStateChangeRefusal::TenantGone,
            tenantId: $tenantId,
            from: null,
            to: $to,
            message: sprintf(
                'Refusing to move tenant [%d] to [%s]: its row was gone when this run read it under the migration '
                .'lock, so nothing was attempted.',
                $tenantId,
                $to->value,
            ),
        );
    }

    /**
     * The tenant row was gone by the time the change was written.
     */
    public static function tenantGone(int $tenantId, TenantState $from, TenantState $to): self
    {
        return new self(
            reason: TenantStateChangeRefusal::TenantGone,
            tenantId: $tenantId,
            from: $from,
            to: $to,
            message: sprintf(
                'Tenant [%d] was gone by the time its move from [%s] to [%s] was written, so nothing was written.',
                $tenantId,
                $from->value,
                $to->value,
            ),
        );
    }

    /**
     * Something else changed the tenant's state while this ran.
     */
    public static function stateChangedUnderUs(
        int $tenantId,
        TenantState $expected,
        TenantState $found,
        TenantState $to,
    ): self {
        return new self(
            reason: TenantStateChangeRefusal::StateChangedUnderUs,
            tenantId: $tenantId,
            from: $expected,
            to: $to,
            message: sprintf(
                'Refusing to move tenant [%d] to [%s]: this run decided that move from state [%s], and the tenant '
                .'is now in state [%s]. Something else changed it while this ran, so whether the move still '
                .'applies is an operator\'s call. Nothing was written.',
                $tenantId,
                $to->value,
                $expected->value,
                $found->value,
            ),
        );
    }
}
