<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Enums;

/**
 * Why a queued job was refused rather than run (Phase 1 deliverable 6,
 * task T9).
 *
 * One vocabulary, used by three things that have to agree: the exception
 * (`OpenTibbStack\Core\Exceptions\TenantJobRefused`), the audit entry's context,
 * and the tests, which assert the reason rather than a message. A message can be
 * reworded; a case cannot change without a proposal.
 *
 * Every case is a **refusal to run**, never a downgrade. There is no case for
 * "ran as central instead" or "ran as a different tenant", because neither
 * happens: a job either runs as the tenant that dispatched it or it fails and is
 * recorded (`AGENTS.md` rule 7).
 *
 * The backed values are what appears in an audit entry's context, so renaming
 * one changes recorded history. Published surface (decision 0014 section 2), so
 * that is a proposal.
 */
enum TenantJobRefusalReason: string
{
    /**
     * A tenant-aware job was dispatched while no tenant was current.
     *
     * Refused at dispatch, so the job never reaches a queue at all — not the
     * central one and not a tenant's. Almost always one of two things: central
     * code that should implement `Spatie\Multitenancy\Jobs\NotTenantAware`, or a
     * dispatch from a context that lost its tenant.
     */
    case NoTenantAtDispatch = 'no_tenant_at_dispatch';

    /**
     * A tenant-aware job reached a worker with no tenant id in its payload.
     *
     * The tenant travels in the payload's context, written there when the tenant
     * was made current. A job without it cannot be run safely in any tenant, and
     * guessing from the queue name it arrived on would be exactly the guess this
     * gate exists to refuse.
     */
    case NoTenantInPayload = 'no_tenant_in_payload';

    /**
     * The payload named a tenant that no longer has a row.
     */
    case TenantNotFound = 'tenant_not_found';

    /**
     * The queue the job arrived on and the tenant in its payload disagree.
     *
     * Either half may be the wrong one and there is no way to tell which, so the
     * job is refused rather than run under whichever is believed. This is what
     * catches a payload rewritten without its list, a job pushed onto a tenant
     * queue by something that did not set the context, and a tenant-aware job
     * that ended up on the central queue.
     */
    case QueueTenantMismatch = 'queue_tenant_mismatch';

    /**
     * The tenant exists but its state does not permit background work.
     *
     * `suspended` is "a notice page; no logins, no API, no background jobs"
     * (MASTERPLAN Phase 1 deliverable 7) and also the state a tenant is held in
     * while it is being created, so this is what keeps work out of a database
     * that is still being built. `exited` has no access except the platform
     * admin's exit tools (decision 0008).
     */
    case StateNotServable = 'state_not_servable';

    /**
     * A one-line explanation, for an operator reading a log or an audit entry.
     */
    public function describe(): string
    {
        return match ($this) {
            self::NoTenantAtDispatch => 'a tenant-aware job was dispatched with no tenant current',
            self::NoTenantInPayload => 'the job payload carries no tenant',
            self::TenantNotFound => 'the tenant named by the job no longer exists',
            self::QueueTenantMismatch => 'the queue the job arrived on names a different tenant than its payload',
            self::StateNotServable => 'the tenant\'s state does not permit background work',
        };
    }
}
