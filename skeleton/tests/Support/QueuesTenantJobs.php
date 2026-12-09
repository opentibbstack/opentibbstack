<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantQueue;
use Tests\Support\Jobs\CentralProbeJob;
use Tests\Support\Jobs\TenantProbeJob;

/**
 * Dispatching and running queued jobs in a test (Phase 1 task T9).
 *
 * ## Tenant rows, not provisioned tenants
 *
 * {@see queueTenant()} saves a tenant row with made-up database credentials and
 * provisions nothing: no `CREATE DATABASE`, no MySQL account, no migration. The
 * probe jobs never query a tenant database, and the switch-tenant task validates
 * the row's shape and then purges the connection rather than connecting, so
 * nothing here ever opens a tenant connection. That keeps these tests fast and —
 * the reason worth writing down — means they leave **no** `ots_t_%_testing`
 * database behind, which the real-tenant harness cannot avoid.
 *
 * The isolation matrix is where the queue is proved against tenants that were
 * provisioned for real. This trait is for the behaviours that are about the job
 * rather than about the database: which tenant a job runs as, and what happens
 * when it may not run at all.
 *
 * ## Running one job
 *
 * {@see runNextJobOn()} reserves and processes exactly one job through Laravel's
 * own `Worker`, which is what fires `JobProcessing` — and therefore what runs
 * spatie's listener and the OTS gate. A test that called `$job->handle()`
 * directly would bypass the whole of job tenancy and prove nothing.
 */
trait QueuesTenantJobs
{
    /**
     * Whether the failed-job listener is already registered for this test.
     */
    private bool $failedJobListenerRegistered = false;

    /**
     * A tenant row in one state, with no database behind it.
     */
    protected function queueTenant(string $subdomain, TenantState $state = TenantState::Active, ?int $id = null): Tenant
    {
        $tenant = new Tenant;

        $attributes = [
            'name' => 'Practice '.$subdomain,
            'subdomain' => $subdomain,
            'database' => 'ots_t_queue_'.str_replace('-', '_', $subdomain),
            'db_username' => 'ots_t_queue_'.str_replace('-', '_', $subdomain),
            'db_password' => 'tenant-db-password-'.$subdomain,
            'state' => $state,
        ];

        if ($id !== null) {
            $attributes['id'] = $id;
        }

        $tenant->forceFill($attributes);

        $tenant->save();

        return $tenant;
    }

    /**
     * Process one job from a queue with Laravel's own worker, so JobProcessing
     * fires and job tenancy runs.
     *
     * @return bool Whether a job was processed.
     */
    protected function workOneJob(string $queue): bool
    {
        if ($this->queueLength($queue) === 0) {
            return false;
        }

        $this->recordFailedJobsLikeQueueWork();

        $worker = $this->worker();

        $worker->runNextJob(
            (string) config('queue.default'),
            $queue,
            $this->workerOptions(),
        );

        return true;
    }

    /**
     * Process a job that has already been reserved, with a tenant made current
     * in between.
     *
     * This is what separates the run-time gate from the pop refusal. The job is
     * reserved with no tenant current, which the queue allows; the caller then
     * makes another tenant current; and only then is the job processed. So
     * `JobProcessing` — and the gate — runs with that other tenant current,
     * while nothing was ever popped from a queue belonging to someone else.
     */
    protected function reserveJobOn(string $queue): ?Job
    {
        Tenant::forgetCurrent();

        $job = Queue::connection((string) config('queue.default'))->pop($queue);

        return $job instanceof Job ? $job : null;
    }

    /**
     * Process one already-reserved job.
     */
    protected function processReservedJob(Job $job): void
    {
        $this->recordFailedJobsLikeQueueWork();

        $this->worker()->process(
            (string) config('queue.default'),
            $job,
            $this->workerOptions(),
        );
    }

    /**
     * Record failed jobs the way `queue:work` records them.
     *
     * Worth being precise about, because it was measured and it is not obvious:
     * `Illuminate\Queue\Jobs\Job::fail()` does **not** write to `failed_jobs`.
     * It marks the job failed, deletes it, calls the job's own `failed()` method
     * and fires `JobFailed`. The row is written by a listener that
     * `Illuminate\Queue\Console\WorkCommand` registers —
     * `WorkCommand::logFailedJob()` — so a test that drives `Worker` directly
     * gets the event and no row.
     *
     * This registers the same listener with the same four arguments, so
     * `failed_jobs` in a test holds what a real `queue:work` would have put
     * there. It is called from {@see workOneJob()} and
     * {@see processReservedJob()}, once per test.
     */
    protected function recordFailedJobsLikeQueueWork(): void
    {
        if ($this->failedJobListenerRegistered) {
            return;
        }

        $this->failedJobListenerRegistered = true;

        Event::listen(function (JobFailed $event): void {
            app('queue.failer')->log(
                $event->connectionName,
                $event->job->getQueue(),
                $event->job->getRawBody(),
                $event->exception,
            );
        });
    }

    /**
     * The framework's own worker.
     *
     * Resolved by its container binding rather than by class name: `Worker`'s
     * constructor takes a `callable $isDownForMaintenance`, which the container
     * cannot autowire, and `queue.worker` is the binding Laravel's own
     * `queue:work` command uses.
     */
    private function worker(): Worker
    {
        $worker = app('queue.worker');

        expect($worker)->toBeInstanceOf(Worker::class);

        return $worker;
    }

    /**
     * How many jobs sit on one queue.
     */
    protected function queueLength(string $queue): int
    {
        return (int) Queue::connection((string) config('queue.default'))->size($queue);
    }

    /**
     * Forget every probe job's record of what it ran.
     */
    protected function forgetProbeJobRuns(): void
    {
        TenantProbeJob::forget();
        CentralProbeJob::forget();
    }

    /**
     * Drain every queue this trait's tests could have written to, by name.
     *
     * @param  list<Tenant>  $tenants
     */
    protected function drainQueues(array $tenants): void
    {
        // With no tenant current, so popping each tenant's queue by name is
        // allowed: the queue refuses a pop of one tenant's queue while another
        // is current, which is the behaviour, not something to work around.
        Tenant::forgetCurrent();

        $queues = [TenantQueue::CENTRAL];

        foreach ($tenants as $tenant) {
            $queues[] = TenantQueue::forTenant($tenant);
        }

        foreach ($queues as $queue) {
            for ($drained = 0; $drained < 20; $drained++) {
                $job = Queue::connection((string) config('queue.default'))->pop($queue);

                if (! $job instanceof Job) {
                    break;
                }

                $job->delete();
            }
        }
    }

    /**
     * One attempt, no retries, no backoff: a refused job must be recorded as
     * failed on its first attempt rather than released back for fifteen minutes.
     */
    private function workerOptions(): WorkerOptions
    {
        return new WorkerOptions(maxTries: 1);
    }
}
