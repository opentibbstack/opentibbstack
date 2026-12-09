<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Exceptions;

use OpenTibbStack\Core\Enums\TenantJobRefusalReason;
use RuntimeException;

/**
 * Thrown when a queued job is refused rather than run (Phase 1 deliverable 6,
 * task T9).
 *
 * `AGENTS.md` rule 7: "Queued jobs must carry their tenant and restore it before
 * running." Every one of these is the refusal half of that rule — a job that
 * cannot be run as the tenant that dispatched it is not run at all. There is no
 * fallback to the central side and no fallback to another tenant, because both
 * are silent and both are the failure tenant isolation exists to prevent.
 *
 * Two places throw it. At **dispatch**, when a tenant-aware job is dispatched
 * with no tenant current or onto a queue belonging to another tenant: nothing is
 * queued, and the caller gets this. At **run time**, from the gate in front of
 * every tenant-aware job: the job is marked failed first, so it is recorded in
 * `failed_jobs`, the `JobFailed` event fires and the job's own `failed()`
 * callback runs, and then this is thrown so the worker reports it.
 *
 * ## What it carries, and what it must never carry
 *
 * The tenant id, the {@see TenantJobRefusalReason} and the queue name. That is
 * the whole of it, deliberately:
 *
 *  - **no practice name.** Decision 0015 classifies `tenants.name` as encrypted
 *    data; a tenant is identified by `id` in anything a log file holds.
 *  - **no payload, and nothing out of it.** A job's payload carries the data the
 *    job works on, which can be personal or clinical (`AGENTS.md` rule 11), and
 *    an exception message reaches logs and error output.
 *  - **no driver message and no previous exception.** A `QueryException` carries
 *    the statement and its bindings (`AGENTS.md` rules 11 and 12).
 *  - **no job class as a property.** The name of the job appears in the message
 *    where it is useful for finding the dispatch site, and it is a class name, so
 *    it carries no data.
 *
 * Published surface: application code catches this, and a module's jobs are
 * subject to the same gate (decision 0014 section 2). The three properties and
 * the reason enum are therefore versioned — changing them needs a proposal
 * (`AGENTS.md` section 10).
 */
final class TenantJobRefused extends RuntimeException
{
    private function __construct(
        public readonly TenantJobRefusalReason $reason,
        public readonly ?int $tenantId,
        public readonly ?string $queue,
        string $message,
    ) {
        parent::__construct($message);
    }

    /**
     * A tenant-aware job was dispatched with no tenant current.
     */
    public static function noTenantAtDispatch(string $job): self
    {
        return new self(
            reason: TenantJobRefusalReason::NoTenantAtDispatch,
            tenantId: null,
            queue: null,
            message: sprintf(
                'Refusing to dispatch [%s]: it is tenant-aware and no tenant is current, so it has no tenant to '
                .'run as. It was not queued, on the central queue or anywhere else. Central work implements '
                .'Spatie\Multitenancy\Jobs\NotTenantAware (AGENTS.md rule 7).',
                $job,
            ),
        );
    }

    /**
     * A queue name was given that belongs to another tenant.
     */
    public static function queueBelongsToAnotherTenant(string $queue, int $currentTenantId): self
    {
        return new self(
            reason: TenantJobRefusalReason::QueueTenantMismatch,
            tenantId: $currentTenantId,
            queue: $queue,
            message: sprintf(
                'Refusing to use queue [%s] while tenant [%d] is current: it belongs to another tenant. A '
                .'tenant\'s work stays on that tenant\'s own queue (AGENTS.md rule 8).',
                $queue,
                $currentTenantId,
            ),
        );
    }

    /**
     * A job that is not tenant-aware named a tenant's queue.
     *
     * Central work on a practice's own list is the same disagreement the
     * run-time gate refuses, so it is refused at dispatch, where the dispatch
     * site is still on the stack and can be fixed.
     */
    public static function centralJobOnTenantQueue(string $queue, string $job): self
    {
        return new self(
            reason: TenantJobRefusalReason::QueueTenantMismatch,
            tenantId: null,
            queue: $queue,
            message: sprintf(
                'Refusing to put [%s] on queue [%s]: the job is not tenant-aware and that queue belongs to a '
                .'tenant. Central work goes on the central queue (AGENTS.md rule 8).',
                $job,
                $queue,
            ),
        );
    }

    /**
     * A job reached a worker and the gate refused it.
     */
    public static function atRunTime(
        TenantJobRefusalReason $reason,
        string $job,
        ?int $tenantId,
        ?string $queue,
    ): self {
        return new self(
            reason: $reason,
            tenantId: $tenantId,
            queue: $queue,
            message: sprintf(
                'Refusing to run [%s] from queue [%s]: %s. The job was recorded as failed and nothing ran as '
                .'the central side or as another tenant (AGENTS.md rule 7).',
                $job,
                $queue ?? 'unknown',
                $reason->describe(),
            ),
        );
    }
}
