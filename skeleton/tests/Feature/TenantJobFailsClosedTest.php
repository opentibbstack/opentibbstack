<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\TenantJobRefusalReason;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Exceptions\TenantJobRefused;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Queue\TenantJobGate;
use OpenTibbStack\Core\Tenancy\TenantQueue;
use Tests\Support\Jobs\CentralProbeJob;
use Tests\Support\Jobs\TenantProbeJob;
use Tests\Support\QueuesTenantJobs;
use Tests\Support\RequiresRedis;
use Tests\Support\RollsBackLandlordRows;

/*
 * A queued job that cannot run as its own tenant fails, and is recorded
 * (Phase 1 deliverable 6, task T9).
 *
 * Every test here asserts the same four things, because "fails closed" is all
 * four and any one of them alone would be a weaker statement:
 *
 *  1. the job did **not** run;
 *  2. it is recorded in `failed_jobs`;
 *  3. a `tenant.job_refused` audit entry names the reason;
 *  4. nothing ran as the central side or as another tenant.
 *
 * The second is the one that needed new code. spatie's
 * MakeQueueTenantAwareAction::findTenant() calls $event->job->delete() before
 * throwing, and Illuminate\Queue\Jobs\Job::fail() returns early on a deleted
 * job — so under the vendor implementation a refused job leaves no failed_jobs
 * row at all, fires no JobFailed event and runs no failed() callback. A
 * practice's work would vanish with one line in a worker log.
 */

uses(RollsBackLandlordRows::class, RequiresRedis::class, QueuesTenantJobs::class);

beforeEach(function (): void {
    $this->requireRedis();
    $this->forgetProbeJobRuns();

    $this->tenant = $this->queueTenant('fails-a');
    $this->other = $this->queueTenant('fails-b');

    DB::connection(LandlordMigrations::CONNECTION)->table('failed_jobs')->delete();
});

afterEach(function (): void {
    $this->drainQueues([$this->tenant, $this->other]);

    Tenant::forgetCurrent();
});

/**
 * Every refusal this test recorded in the central audit log, with its reason.
 *
 * Read through the model, because `context` is encrypted (decision 0016) and the
 * `EncryptedJson` cast is the only thing that may decrypt it.
 *
 * Scoped to the entries after the test's own baseline. The audit log is
 * append-only, so since task P2-T0d — when the real-tenant files stopped dropping
 * the table between tests — the refusals another file wrote are still there, and
 * the exact lists asserted below are about this test's own job. Found by the
 * `--order-by=random` run of that task: Tests\Feature\TenantStateMatrixTest
 * refuses two queued jobs of its own.
 *
 * @return list<string>
 */
function refusalReasons(int $baseline): array
{
    $reasons = [];

    $entries = AuditEntry::query()
        ->where('id', '>', $baseline)
        ->where('action', TenantJobGate::AUDIT_ACTION)
        ->get();

    foreach ($entries as $entry) {
        $context = $entry->context;

        if (is_array($context) && is_string($context['reason'] ?? null)) {
            $reasons[] = $context['reason'];
        }
    }

    return $reasons;
}

/**
 * How many rows sit in failed_jobs.
 */
function failedJobCount(): int
{
    return DB::connection(LandlordMigrations::CONNECTION)->table('failed_jobs')->count();
}

/**
 * Push one probe payload that claims a tenant, straight onto a queue, bypassing
 * the dispatch-time checks.
 *
 * This is how a test reaches the run-time gate with a payload the dispatcher
 * would never have produced: a tenant id in the context and a queue name that
 * does not match it, or a tenant that is about to be deleted. It is the shape of
 * a payload that was tampered with, or written by an older version of the
 * platform, which is exactly what the gate is in front of.
 */
function pushProbePayload(string $queue, ?int $tenantId, string $marker): void
{
    $payload = [
        'uuid' => $marker,
        'id' => $marker,
        'displayName' => TenantProbeJob::class,
        'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
        'maxTries' => 1,
        'attempts' => 0,
        'data' => [
            'commandName' => TenantProbeJob::class,
            'command' => serialize(new TenantProbeJob($marker)),
        ],
    ];

    if ($tenantId !== null) {
        $payload['illuminate:log:context'] = ['data' => ['tenantId' => serialize($tenantId)]];
    }

    Tenant::forgetCurrent();

    Queue::connection((string) config('queue.default'))->pushRaw((string) json_encode($payload), $queue);
}

it('fails a job whose tenant id is missing from the payload', function (): void {
    pushProbePayload(TenantQueue::forTenant($this->tenant), null, 'marker-no-tenant-end');

    $this->workOneJob(TenantQueue::forTenant($this->tenant));

    expect(TenantProbeJob::$ran)->toBe([])
        ->and(failedJobCount())->toBe(1)
        ->and(refusalReasons($this->landlordAuditBaseline))->toBe([TenantJobRefusalReason::NoTenantInPayload->value]);
});

it('fails a job whose tenant row is gone', function (): void {
    $queue = TenantQueue::forTenant($this->tenant);
    $id = (int) $this->tenant->getKey();

    $this->tenant->makeCurrent();
    dispatch(new TenantProbeJob('marker-gone-end'));

    Tenant::forgetCurrent();

    // The row goes between dispatch and run, which is what a tenant deleted by
    // hand, or a landlord restored from an older backup, looks like.
    DB::connection(LandlordMigrations::CONNECTION)->table('tenants')->where('id', $id)->delete();

    $this->workOneJob($queue);

    expect(TenantProbeJob::$ran)->toBe([])
        ->and(failedJobCount())->toBe(1)
        ->and(refusalReasons($this->landlordAuditBaseline))->toBe([TenantJobRefusalReason::TenantNotFound->value]);
});

it('fails a job for a suspended tenant', function (): void {
    // MASTERPLAN Phase 1 deliverable 7: suspended is "a notice page; no logins,
    // no API, no background jobs".
    $queue = TenantQueue::forTenant($this->tenant);

    $this->tenant->makeCurrent();
    dispatch(new TenantProbeJob('marker-suspended-end'));

    Tenant::forgetCurrent();

    $this->tenant->forceFill(['state' => TenantState::Suspended])->save();

    $this->workOneJob($queue);

    expect(TenantProbeJob::$ran)->toBe([])
        ->and(failedJobCount())->toBe(1)
        ->and(refusalReasons($this->landlordAuditBaseline))->toBe([TenantJobRefusalReason::StateNotServable->value]);
});

it('fails a job for an exited tenant', function (): void {
    $queue = TenantQueue::forTenant($this->tenant);

    $this->tenant->makeCurrent();
    dispatch(new TenantProbeJob('marker-exited-end'));

    Tenant::forgetCurrent();

    $this->tenant->forceFill(['state' => TenantState::Exited])->save();

    $this->workOneJob($queue);

    expect(TenantProbeJob::$ran)->toBe([])
        ->and(failedJobCount())->toBe(1)
        ->and(refusalReasons($this->landlordAuditBaseline))->toBe([TenantJobRefusalReason::StateNotServable->value]);
});

it('fails a job for a tenant that is mid-provisioning', function (): void {
    // CreateTenant holds a tenant suspended for the whole of its work and flips
    // it to active last, so "suspended with an empty database" is what a tenant
    // being built right now looks like. The gate refuses on the state before any
    // connection to that half-built database is attempted.
    $building = $this->queueTenant('fails-building', TenantState::Suspended);

    $queue = TenantQueue::forTenant($building);

    pushProbePayload($queue, (int) $building->getKey(), 'marker-building-end');

    $this->workOneJob($queue);

    expect(TenantProbeJob::$ran)->toBe([])
        ->and(failedJobCount())->toBe(1)
        ->and(refusalReasons($this->landlordAuditBaseline))->toBe([TenantJobRefusalReason::StateNotServable->value]);
});

it('fails a job whose queue name names a different tenant than its payload', function (): void {
    // The payload says one tenant, the list says another. Either half could be
    // the wrong one and there is no way to tell which, so neither is believed.
    $queue = TenantQueue::forTenant($this->other);

    pushProbePayload($queue, (int) $this->tenant->getKey(), 'marker-mismatch-end');

    $this->workOneJob($queue);

    expect(TenantProbeJob::$ran)->toBe([])
        ->and(failedJobCount())->toBe(1)
        ->and(refusalReasons($this->landlordAuditBaseline))->toBe([TenantJobRefusalReason::QueueTenantMismatch->value]);
});

it('refuses a tenant-aware job found on the central queue', function (): void {
    // The symmetric half of the same check, and what makes the connector's
    // central-by-default fallback safe: work that reached the central queue is
    // refused rather than run as whatever its payload claims.
    pushProbePayload(TenantQueue::CENTRAL, (int) $this->tenant->getKey(), 'marker-central-mismatch-end');

    $this->workOneJob(TenantQueue::CENTRAL);

    expect(TenantProbeJob::$ran)->toBe([])
        ->and(failedJobCount())->toBe(1)
        ->and(refusalReasons($this->landlordAuditBaseline))->toBe([TenantJobRefusalReason::QueueTenantMismatch->value]);
});

it('runs a NotTenantAware job on the central queue without gating it', function (): void {
    // The negative of the test above. Awareness is decided before the gate, so
    // central work on the central queue never reaches it: it runs, with no
    // tenant current, and nothing is refused or recorded.
    $marker = 'marker-central-ok-end';

    Tenant::forgetCurrent();
    dispatch(new CentralProbeJob($marker));

    expect($this->workOneJob(TenantQueue::CENTRAL))->toBeTrue();

    expect(CentralProbeJob::$ran)->toBe([['marker' => $marker, 'tenant' => null]])
        ->and(failedJobCount())->toBe(0)
        ->and(refusalReasons($this->landlordAuditBaseline))->toBe([]);
});

it('refuses a pop of another tenant\'s queue', function (): void {
    // The pop refusal on its own, kept separate from the gate tests: this is the
    // queue name rule, not the run-time gate, and it fires before any job is
    // reserved.
    $this->other->makeCurrent();

    expect(fn (): mixed => Queue::connection((string) config('queue.default'))
        ->pop(TenantQueue::forTenant($this->tenant)))
        ->toThrow(TenantJobRefused::class);
});

it('records a failure rather than deleting the job', function (): void {
    // The regression test for the vendor behaviour this override exists to
    // close. spatie's findTenant() deletes the job and then throws, and
    // Job::fail() is a no-op on a deleted job — so under the vendor
    // implementation there is no failed_jobs row to find. If a vendor upgrade
    // ever stops the OTS override being called, this is the test that says so.
    pushProbePayload(TenantQueue::forTenant($this->tenant), null, 'marker-recorded-end');

    $this->workOneJob(TenantQueue::forTenant($this->tenant));

    $row = DB::connection(LandlordMigrations::CONNECTION)->table('failed_jobs')->first();

    expect($row)->not->toBeNull()
        ->and((string) ($row->exception ?? ''))->toContain(TenantJobRefused::class);
});

it('names a tenant by id and never by practice name in a refusal', function (): void {
    // AGENTS.md rules 11 and 12, and decision 0015: the exception and the audit
    // context carry the tenant id, the reason and the queue name, and nothing
    // else.
    pushProbePayload(TenantQueue::CENTRAL, (int) $this->tenant->getKey(), 'marker-naming-end');

    $this->workOneJob(TenantQueue::CENTRAL);

    $row = DB::connection(LandlordMigrations::CONNECTION)->table('failed_jobs')->first();

    $exception = (string) ($row->exception ?? '');

    expect($exception)->not->toContain((string) $this->tenant->name)
        ->and($exception)->not->toContain((string) $this->tenant->getAttribute('database'))
        ->and($exception)->not->toContain((string) $this->tenant->getAttribute('db_username'));
});
