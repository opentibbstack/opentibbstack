<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Queue;

use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobRetryRequested;
use OpenTibbStack\Core\Exceptions\TenantJobRefused;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Spatie\Multitenancy\Actions\MakeQueueTenantAwareAction;
use Spatie\Multitenancy\Contracts\IsTenant;

/**
 * Makes a queued job run as its own tenant, or fail (Phase 1 deliverable 6,
 * task T9).
 *
 * Registered as `multitenancy.actions.make_queue_tenant_aware_action`, which is
 * the extension point the package documents for exactly this.
 *
 * ## What is inherited, and why only one method is overridden
 *
 * Everything about *carrying* the tenant is spatie's and is left alone: the
 * `JobProcessing` and `JobRetryRequested` listeners, reading the tenant id out
 * of the payload's context, deciding whether a job is tenant-aware, restoring
 * the tenant that was current before the job on `JobProcessed` and
 * `JobExceptionOccurred`, and forgetting the tenant for a job that opted out.
 * That is a working implementation of `AGENTS.md` rule 7's first half and there
 * is no reason to write another.
 *
 * `findTenant()` is the only override, and `isTenantAware()` deliberately is
 * **not** one: the parent decides awareness by unserialising the command out of
 * the payload, and `unserialize()` is banned in OTS code
 * (`skeleton/phpstan-disallowed.neon`, `ots.unserialize`) for the reason that a
 * payload an attacker who reached Redis controls is the last thing to
 * unserialise.
 *
 * Be clear about what overriding the narrow method does and does not buy. It
 * keeps the `ots.unserialize` identifier out of OTS source; it does not keep
 * the payload from being unserialised. The parent still calls `unserialize()`
 * on it — twice in `isTenantAware()`, which this override calls through, and
 * once more when a retry reads the tenant id out of the payload context — and
 * Laravel's own worker unserialises the command to run the job in any case.
 * There is no version of a queued job that is never unserialised.
 *
 * What makes that acceptable is not this class: it is that the payload is not
 * attacker-supplied. Redis listens on the app server and is reached from the
 * app server only (decision 0002), so anything in a payload was put there by
 * OTS. The ban exists so that no OTS code ever unserialises something that did
 * arrive from outside, and so that reaching for it is a decision somebody has
 * to argue for rather than one a diff can slip through.
 *
 * ## What the override changes: a refusal is recorded
 *
 * The parent's `findTenant()` calls `$event->job->delete()` and then throws,
 * in both the "no tenant id" and "tenant not found" branches. Deleting first is
 * the problem: `Illuminate\Queue\Jobs\Job::fail()` returns early when the job is
 * already deleted, so the job can never be failed afterwards. There is no
 * `failed_jobs` row, no `JobFailed` event and no `failed()` callback on the job —
 * the work simply vanishes, leaving one line in a worker log as the only trace
 * that a practice's job was dropped.
 *
 * This override instead:
 *
 *  1. asks {@see TenantJobGate} the four questions, which adds the queue/payload
 *     agreement check and the tenant-state check the parent does not have;
 *  2. **fails** the job — `$job->fail()` before anything deletes it — so it is
 *     recorded in `failed_jobs`, `JobFailed` fires and the job's own `failed()`
 *     callback runs;
 *  3. writes one `tenant.job_refused` audit entry and reports the exception;
 *  4. throws, so the worker reports it too and nothing runs.
 *
 * Nothing runs as the central side and nothing runs as another tenant. There is
 * no path through this method that returns a tenant the gate refused.
 *
 * ## The one thing to watch on a vendor upgrade
 *
 * This class depends on a `protected` method of a vendor class, `findTenant()`,
 * and on `resolveTenantId()` beside it. A spatie release that renames or
 * restructures either would stop this override being called — and the dangerous
 * direction is silent, because the parent's behaviour is to delete the job.
 * `it('records a failure rather than deleting the job')` in
 * `skeleton/tests/Feature/TenantJobFailsClosedTest.php` is the regression test
 * for precisely that: it asserts a `failed_jobs` row exists, which the parent
 * implementation cannot produce.
 *
 * Internal (decision 0014 section 3).
 */
final class MakeQueueTenantAware extends MakeQueueTenantAwareAction
{
    /**
     * The tenant this job must run as, or a refusal.
     *
     * @throws TenantJobRefused
     */
    protected function findTenant(JobProcessing|JobRetryRequested $event): IsTenant
    {
        $payloadTenantId = $this->payloadTenantId($event);
        $tenant = $this->tenantRow($payloadTenantId);
        $queue = $event instanceof JobProcessing ? $event->job->getQueue() : null;

        $gate = app(TenantJobGate::class);

        $reason = $gate->reasonToRefuse($payloadTenantId, $tenant, $queue);

        if ($reason === null) {
            // Guaranteed non-null by the gate: a null tenant is TenantNotFound.
            /** @var Tenant $tenant */
            return $tenant;
        }

        $job = $this->jobName($event);

        $refusal = TenantJobRefused::atRunTime($reason, $job, $payloadTenantId, $queue);

        // Before anything deletes it, which is the whole difference from the
        // parent implementation. See the class docblock.
        if ($event instanceof JobProcessing) {
            $event->job->fail($refusal);
        }

        $gate->record($refusal, $job);

        throw $refusal;
    }

    /**
     * The tenant id in the payload's context, as an int, or null.
     *
     * `resolveTenantId()` is the parent's: it reads the hydrated context for a
     * job being processed, and the serialised payload context for a
     * `queue:retry`, where the context has not been hydrated yet. Anything that
     * is not a positive integer is treated as absent rather than coerced — a
     * tenant id is a primary key, and `(int) 'nonsense'` is 0, which would be a
     * lookup for a tenant that cannot exist.
     */
    private function payloadTenantId(JobProcessing|JobRetryRequested $event): ?int
    {
        $raw = $this->resolveTenantId($event);

        if (is_int($raw)) {
            return $raw > 0 ? $raw : null;
        }

        if (is_string($raw) && ctype_digit($raw) && $raw !== '0') {
            return (int) $raw;
        }

        return null;
    }

    /**
     * The tenant row for an id, through the configured tenant model.
     */
    private function tenantRow(?int $id): ?Tenant
    {
        if ($id === null) {
            return null;
        }

        // The configured tenant model, so an application that subclasses it gets
        // its own. TenancyServiceProvider refuses to boot with a model that is
        // not this one or a subclass of it, which is what makes the narrowing
        // below safe rather than a bet.
        $tenant = app(IsTenant::class)->newQuery()->find($id);

        return $tenant instanceof Tenant ? $tenant : null;
    }

    /**
     * The job's name, for the refusal and the audit entry.
     *
     * A class name or a queue display name, never anything out of the payload's
     * data (`AGENTS.md` rule 11).
     */
    private function jobName(JobProcessing|JobRetryRequested $event): string
    {
        if ($event instanceof JobProcessing) {
            return $event->job->resolveName();
        }

        $payload = $event->payload();

        $name = $payload['displayName'] ?? null;

        if (! is_string($name)) {
            $data = $payload['data'] ?? null;

            $name = is_array($data) ? ($data['commandName'] ?? null) : null;
        }

        return is_string($name) ? $name : 'unknown';
    }
}
