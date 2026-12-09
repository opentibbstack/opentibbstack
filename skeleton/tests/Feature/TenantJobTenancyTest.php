<?php

declare(strict_types=1);

use OpenTibbStack\Core\Exceptions\TenantJobRefused;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantQueue;
use Tests\Support\Jobs\CentralProbeJob;
use Tests\Support\Jobs\TenantProbeJob;
use Tests\Support\QueuesTenantJobs;
use Tests\Support\RefreshesLandlordDatabase;
use Tests\Support\RequiresRedis;

/*
 * Which tenant a queued job runs as (Phase 1 deliverable 6, task T9).
 *
 * MASTERPLAN's acceptance check is "A queued job dispatched in tenant A runs in
 * tenant A after a worker restart", and AGENTS.md rule 7 is "Queued jobs must
 * carry their tenant and restore it before running". This file is that, measured
 * through Laravel's own worker so JobProcessing fires and job tenancy actually
 * runs — a test that called handle() directly would prove nothing about tenancy.
 *
 * The worker restart is simulated by forgetting the tenant between dispatch and
 * run, which is the state a fresh worker process is in: the tenant has to come
 * back out of the payload, because there is nowhere else for it to come from.
 *
 * These tenants are rows with no database behind them (Tests\Support\QueuesTenantJobs),
 * so this file provisions nothing and leaves no database on the server. The
 * queue is proved against provisioned tenants by the isolation matrix.
 */

uses(RefreshesLandlordDatabase::class, RequiresRedis::class, QueuesTenantJobs::class);

beforeEach(function (): void {
    $this->requireRedis();
    $this->forgetProbeJobRuns();

    $this->tenantA = $this->queueTenant('job-a');
    $this->tenantB = $this->queueTenant('job-b');
});

afterEach(function (): void {
    $this->drainQueues([$this->tenantA, $this->tenantB]);

    Tenant::forgetCurrent();
});

it('runs a tenant-aware job as the tenant that dispatched it', function (): void {
    $markerA = 'marker-job-a-end';
    $markerB = 'marker-job-b-end';

    $this->tenantA->makeCurrent();
    dispatch(new TenantProbeJob($markerA));

    $this->tenantB->makeCurrent();
    dispatch(new TenantProbeJob($markerB));

    // The worker restart: nothing is current any more, so the tenant can only
    // come back out of each payload.
    Tenant::forgetCurrent();

    expect($this->workOneJob(TenantQueue::forTenant($this->tenantA)))->toBeTrue()
        ->and($this->workOneJob(TenantQueue::forTenant($this->tenantB)))->toBeTrue();

    expect(TenantProbeJob::markersFor((int) $this->tenantA->getKey()))->toBe([$markerA])
        ->and(TenantProbeJob::markersFor((int) $this->tenantB->getKey()))->toBe([$markerB])
        ->and(TenantProbeJob::markersFor(null))->toBe([]);
});

it('cannot run tenant A\'s job as tenant B', function (): void {
    // The timing is what makes this prove the gate rather than the pop refusal.
    // The job is reserved with no tenant current, which the queue allows; only
    // then is tenant B made current; only then is the job processed. So
    // JobProcessing — and the gate — runs with B current, and nothing was ever
    // popped from a queue belonging to someone else. The pop refusal has its own
    // test in TenantJobFailsClosedTest.
    $marker = 'marker-job-a-end';

    $this->tenantA->makeCurrent();
    dispatch(new TenantProbeJob($marker));

    $job = $this->reserveJobOn(TenantQueue::forTenant($this->tenantA));

    expect($job)->not->toBeNull();

    $this->tenantB->makeCurrent();

    expect(Tenant::current()?->getKey())->toBe($this->tenantB->getKey());

    $this->processReservedJob($job);

    // It ran as A, the tenant in its payload, and not as B, the tenant that
    // happened to be current when the worker picked it up.
    expect(TenantProbeJob::markersFor((int) $this->tenantA->getKey()))->toBe([$marker])
        ->and(TenantProbeJob::markersFor((int) $this->tenantB->getKey()))->toBe([]);
});

it('refuses to dispatch a tenant-aware job with no tenant current', function (): void {
    Tenant::forgetCurrent();

    expect(fn (): mixed => dispatch(new TenantProbeJob('marker-never-end')))
        ->toThrow(TenantJobRefused::class);

    // It did not land on the central queue, or on either tenant's.
    expect($this->queueLength(TenantQueue::CENTRAL))->toBe(0)
        ->and($this->queueLength(TenantQueue::forTenant($this->tenantA)))->toBe(0)
        ->and($this->queueLength(TenantQueue::forTenant($this->tenantB)))->toBe(0);
});

it('forgets the tenant for a job that opted out of tenancy', function (): void {
    // A measurement rather than a claim. Task T7's notes said a job that opts
    // out "inherits whatever the previous job left current"; spatie's
    // MakeQueueTenantAwareAction::bindOrForgetCurrentTenant() calls
    // forgetCurrent() for such a job, so it does not. This asserts which.
    $marker = 'marker-central-end';

    Tenant::forgetCurrent();
    dispatch(new CentralProbeJob($marker));

    // A tenant is current when the worker picks it up, and must not be when the
    // job runs.
    $this->tenantA->makeCurrent();

    expect($this->workOneJob(TenantQueue::CENTRAL))->toBeTrue();

    expect(CentralProbeJob::$ran)->toBe([['marker' => $marker, 'tenant' => null]]);
});

it('restores the tenant that was current before the job', function (): void {
    // Spatie's behaviour, asserted because the OTS action subclasses the class
    // that implements it: a worker that processed a job inside a request or a
    // command must not leave the caller with a different tenant.
    //
    // Reserved first and processed after B is made current, for the same reason
    // as the test above: popping tenant A's queue while B is current is itself
    // refused, so it has to be the processing step that happens under B.
    $this->tenantA->makeCurrent();
    dispatch(new TenantProbeJob('marker-job-a-end'));

    $job = $this->reserveJobOn(TenantQueue::forTenant($this->tenantA));

    expect($job)->not->toBeNull();

    $this->tenantB->makeCurrent();

    $this->processReservedJob($job);

    expect(Tenant::current()?->getKey())->toBe($this->tenantB->getKey());
});
