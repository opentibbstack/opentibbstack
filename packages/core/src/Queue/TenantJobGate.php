<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Queue;

use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Enums\TenantJobRefusalReason;
use OpenTibbStack\Core\Exceptions\TenantJobRefused;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantQueue;
use OpenTibbStack\Core\Tenancy\TenantWorkStates;
use Throwable;

/**
 * Decides whether a tenant-aware job may run, and records it when it may not
 * (Phase 1 deliverable 6, task T9).
 *
 * `AGENTS.md` rule 7: "Queued jobs must carry their tenant and restore it before
 * running." This is the half that says what happens when they cannot. Four
 * questions, in order, and any one of them refuses the job:
 *
 *  1. **is there a tenant in the payload?** The tenant travels as an id in the
 *     payload's context. Without it there is no tenant to run as, and the queue
 *     name is not an acceptable substitute — inferring the tenant from the list
 *     a job happens to sit on is exactly the guess this gate exists to refuse.
 *  2. **does that tenant still exist?**
 *  3. **does the queue agree with the payload?** The check is symmetric: a job
 *     whose payload names tenant A must be on tenant A's queue. One on
 *     `ots-central`, on another tenant's queue, or on a queue that is not an OTS
 *     name at all, is refused. Either half could be the wrong one and there is no
 *     way to tell which, so neither is believed. This is also what makes the
 *     connector's central-by-default fallback safe to rely on: work that slipped
 *     onto the central queue fails closed here instead of running as whatever
 *     its payload claims.
 *  4. **does the tenant's state permit background work?**
 *     {@see TenantWorkStates} answers, and it is the same answer the scheduled
 *     selector uses, so a state cannot permit one and refuse the other.
 *
 * A job that is **not** tenant-aware never reaches this gate: awareness is
 * decided before it runs, and central work on the central queue is none of this
 * class's business.
 *
 * ## A refusal is recorded, never silently dropped
 *
 * This is the defect in the vendor path that the gate exists to close.
 * `Spatie\Multitenancy\Actions\MakeQueueTenantAwareAction::findTenant()` calls
 * `$event->job->delete()` **before** throwing, and
 * `Illuminate\Queue\Jobs\Job::fail()` returns early on a deleted job — so the job
 * cannot afterwards be failed: no `failed_jobs` row, no `JobFailed` event, no
 * `failed()` callback, nothing but a line in the worker's log.
 * {@see MakeQueueTenantAware} fails the job first instead, and then
 * {@see record()} writes the audit entry.
 *
 * Internal (decision 0014 section 3).
 */
final class TenantJobGate
{
    /**
     * The audit action a refusal writes. Public because the tests, the audit
     * viewer (Phase 4) and the documentation all name it.
     */
    public const string AUDIT_ACTION = 'tenant.job_refused';

    /**
     * The audit subject type: a kind of thing, not a class name.
     */
    public const string AUDIT_SUBJECT = 'tenant';

    public function __construct(private readonly WritesAudit $audit) {}

    /**
     * Why this job must not run, or null when it may.
     *
     * @param  int|null  $payloadTenantId  The tenant id in the job's payload context.
     * @param  Tenant|null  $tenant  That tenant's row, when it was found.
     * @param  string|null  $queue  The queue the job arrived on. Null for a
     *                              `queue:retry`, which has no reserved job and
     *                              therefore no queue to compare — question 3 is
     *                              skipped there and the other three still hold.
     */
    public function reasonToRefuse(?int $payloadTenantId, ?Tenant $tenant, ?string $queue): ?TenantJobRefusalReason
    {
        if ($payloadTenantId === null) {
            return TenantJobRefusalReason::NoTenantInPayload;
        }

        if ($tenant === null) {
            return TenantJobRefusalReason::TenantNotFound;
        }

        if ($queue !== null && TenantQueue::tenantIdIn($queue) !== $payloadTenantId) {
            return TenantJobRefusalReason::QueueTenantMismatch;
        }

        if (! TenantWorkStates::permitsBackgroundWork($tenant->state)) {
            return TenantJobRefusalReason::StateNotServable;
        }

        return null;
    }

    /**
     * Record a refusal: one audit entry, and the exception in the log.
     *
     * The entry carries the reason, the job's class name and the queue name. It
     * does **not** carry the payload: a job's payload holds the data the job
     * works on, which can be personal or clinical (`AGENTS.md` rule 11), and an
     * audit context is stored and later displayed.
     *
     * The audit write is tolerant of its own failure — reported, never rethrown.
     * The job has already been failed and recorded in `failed_jobs` by the time
     * this runs, so a landlord database that cannot be reached must not replace
     * the refusal the caller is about to see with a different exception.
     * `writeTolerantly()` is deliberately not used: that allowlist is
     * `ots:migrate-landlord` alone and
     * `skeleton/tests/Architecture/TolerantAuditWriteAllowlistTest.php` fails if
     * a second caller appears.
     */
    public function record(TenantJobRefused $refusal, string $job): void
    {
        report($refusal);

        try {
            $this->audit->write(
                action: self::AUDIT_ACTION,
                subjectType: self::AUDIT_SUBJECT,
                subjectId: $refusal->tenantId === null ? null : (string) $refusal->tenantId,
                tenantId: $refusal->tenantId,
                context: [
                    'reason' => $refusal->reason->value,
                    'job' => $job,
                    'queue' => $refusal->queue,
                ],
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
