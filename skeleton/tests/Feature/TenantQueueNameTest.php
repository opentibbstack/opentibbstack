<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use OpenTibbStack\Core\Exceptions\TenantJobRefused;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Queue\OtsRedisQueue;
use OpenTibbStack\Core\Tenancy\TenantQueue;
use Tests\Support\Jobs\CentralProbeJob;
use Tests\Support\Jobs\TenantProbeJob;
use Tests\Support\RequiresRedis;
use Tests\Support\TestRedisKeyspace;

/*
 * The queue name, as the framework composes it (Phase 1 task T9).
 *
 * The isolation matrix proves the surface with real tenants. This file proves the
 * mechanical facts that make the matrix's result mean what it says, and it does
 * so without provisioning anything: the tenant is bound as current the way
 * spatie binds it, so this file creates no database, no MySQL account and no
 * tenant row.
 *
 * ## The trap this file exists for
 *
 * `Illuminate\Queue\RedisQueue::getQueue()` and `getQueueRedisKey()` both
 * evaluate `enum_value($queue) ?: $this->default` **before** anything else gets
 * to see the argument, and `$this->default` is the `queue` key of the connection
 * configuration, read once when the connection was first resolved. So a queue
 * connection that was resolved before any tenant was current carries the central
 * queue name inside it, and a dispatch with no queue name of its own cannot be
 * told apart from a dispatch that asked for the central queue by name — unless
 * the framework stops reading `$this->default` altogether.
 *
 * Every test here therefore resolves the queue connection **first**, with no
 * tenant current, and only then makes a tenant current. That ordering is the
 * test: with it the wrong implementation puts a tenant's job on the central
 * queue, and without it the wrong implementation passes.
 */

uses(RequiresRedis::class);

beforeEach(function (): void {
    $this->requireRedis();

    TenantProbeJob::forget();
    CentralProbeJob::forget();
});

afterEach(function (): void {
    forgetQueueProbeTenant();

    foreach (queueProbeKeys() as $key) {
        Redis::connection()->command('del', [$key]);
    }
});

/**
 * A tenant model with an id and nothing else.
 *
 * Enough for the queue, which reads the primary key and no other column, and
 * deliberately not a provisioned tenant: this file is about queue names, not
 * databases.
 */
function queueProbeTenant(int $id): Tenant
{
    $tenant = new Tenant;
    $tenant->id = $id;

    return $tenant;
}

/**
 * Bind a tenant as current the way spatie's BindAsCurrentTenant does, without
 * running the switch-tenant tasks.
 *
 * `SwitchTenantDatabase` needs a provisioned tenant and this file provisions
 * nothing, so the whole TasksCollection cannot run. What the queue reads is the
 * container binding and the context key, which is exactly what this sets.
 */
function makeQueueProbeTenantCurrent(Tenant $tenant): void
{
    app()->forgetInstance('currentTenant');
    app()->instance('currentTenant', $tenant);

    Context::forget('tenantId');
    Context::add('tenantId', $tenant->getKey());
}

function forgetQueueProbeTenant(): void
{
    app()->forgetInstance('currentTenant');

    Context::forget('tenantId');
}

/**
 * Resolve the queue connection while no tenant is current, which is what bakes
 * the central queue name into the connection's own default.
 */
function resolveQueueBeforeAnyTenant(): void
{
    forgetQueueProbeTenant();

    Queue::connection()->size();
}

/**
 * The unprefixed Redis list name for one queue, as Laravel composes it.
 */
function queueProbeList(string $queue): string
{
    return 'queues:'.$queue;
}

/**
 * Every unprefixed key this file could have written, for the teardown.
 *
 * @return list<string>
 */
function queueProbeKeys(): array
{
    $keys = [];

    foreach (['ots-central', 'ots-t-7', 'ots-t-70', 'ots-t-7:high', 'ots-t-7:ots-t-7', 'default'] as $queue) {
        $list = queueProbeList($queue);

        $keys[] = $list;
        $keys[] = $list.':notify';
        $keys[] = $list.':delayed';
        $keys[] = $list.':reserved';
    }

    return $keys;
}

/**
 * How many entries sit on one queue's list.
 */
function queueProbeLength(string $queue): int
{
    return (int) Redis::connection()->command('llen', [queueProbeList($queue)]);
}

it('puts a job dispatched with no queue name onto the tenant queue, not the central one', function (): void {
    // The connection is resolved first, with no tenant current, so its own
    // default is the central queue name. See the file docblock.
    resolveQueueBeforeAnyTenant();

    makeQueueProbeTenantCurrent(queueProbeTenant(7));

    dispatch(new TenantProbeJob('marker-tenant-7-end'));

    expect(queueProbeLength('ots-t-7'))->toBe(1)
        ->and(queueProbeLength('ots-central'))->toBe(0);
});

it('puts a raw payload pushed with no queue name onto the tenant queue', function (): void {
    // The same path the queue isolation case uses to write its marker.
    resolveQueueBeforeAnyTenant();

    makeQueueProbeTenantCurrent(queueProbeTenant(7));

    Queue::pushRaw((string) json_encode([
        'id' => 'ots-queue-name-probe',
        'displayName' => 'ots-queue-name-probe',
        'marker' => 'marker-tenant-7-end',
    ]));

    expect(queueProbeLength('ots-t-7'))->toBe(1)
        ->and(queueProbeLength('ots-central'))->toBe(0);
});

it('puts a central job under ots-central', function (): void {
    // Both ways a job can be central: it opted out of tenancy while a tenant was
    // current, and it was dispatched with no tenant current at all.
    resolveQueueBeforeAnyTenant();

    makeQueueProbeTenantCurrent(queueProbeTenant(7));

    dispatch(new CentralProbeJob('marker-central-while-tenant-7-end'));

    forgetQueueProbeTenant();

    dispatch(new CentralProbeJob('marker-central-no-tenant-end'));

    expect(queueProbeLength('ots-central'))->toBe(2)
        ->and(queueProbeLength('ots-t-7'))->toBe(0);
});

it('composes a lane inside the tenant queue', function (): void {
    resolveQueueBeforeAnyTenant();

    makeQueueProbeTenantCurrent(queueProbeTenant(7));

    dispatch((new TenantProbeJob('marker-tenant-7-high-end'))->onQueue('high'));

    expect(queueProbeLength('ots-t-7:high'))->toBe(1)
        ->and(queueProbeLength('ots-t-7'))->toBe(0)
        ->and(queueProbeLength('ots-central'))->toBe(0);
});

it('refuses a queue name carrying another tenant\'s prefix', function (): void {
    resolveQueueBeforeAnyTenant();

    makeQueueProbeTenantCurrent(queueProbeTenant(7));

    expect(fn (): mixed => dispatch((new TenantProbeJob('marker-never-end'))->onQueue('ots-t-70')))
        ->toThrow(TenantJobRefused::class);

    // And nothing was queued anywhere by the attempt.
    expect(queueProbeLength('ots-t-70'))->toBe(0)
        ->and(queueProbeLength('ots-t-7'))->toBe(0)
        ->and(queueProbeLength('ots-central'))->toBe(0);
});

it('refuses a central job aimed at a tenant queue', function (): void {
    resolveQueueBeforeAnyTenant();

    expect(fn (): mixed => dispatch((new CentralProbeJob('marker-never-end'))->onQueue('ots-t-7')))
        ->toThrow(TenantJobRefused::class);

    expect(queueProbeLength('ots-t-7'))->toBe(0)
        ->and(queueProbeLength('ots-central'))->toBe(0);
});

it('does not double-prefix a re-pushed job', function (): void {
    // The queue:retry path: a payload is pushed again with the queue name it
    // already carries, while its own tenant is current. The name is already
    // qualified, so it is used as it is rather than becoming a lane of itself.
    resolveQueueBeforeAnyTenant();

    makeQueueProbeTenantCurrent(queueProbeTenant(7));

    Queue::pushRaw((string) json_encode(['id' => 'ots-requeue-probe']), 'ots-t-7');

    expect(queueProbeLength('ots-t-7'))->toBe(1)
        ->and(queueProbeLength('ots-t-7:ots-t-7'))->toBe(0);
});

it('refuses an off-pattern queue lane rather than quietly dropping it', function (): void {
    // Dropping the lane would move the work to a different queue than the caller
    // named and say nothing, which on a platform where a queue name is an
    // isolation boundary is the worst of the three options.
    resolveQueueBeforeAnyTenant();

    makeQueueProbeTenantCurrent(queueProbeTenant(7));

    expect(fn (): mixed => dispatch((new TenantProbeJob('marker-never-end'))->onQueue('NOT A LANE')))
        ->toThrow(RuntimeException::class);
});

it('resolves the queue connection to the OTS queue class', function (): void {
    // The driver pin. The switch-tenant task only writes configuration; this is
    // the class that actually keeps one practice's jobs off another's list, so a
    // swap back to Laravel's own redis driver has to fail a test.
    expect(config('queue.connections.redis.driver'))->toBe(OtsRedisQueue::DRIVER)
        ->and(config('queue.connections.redis.queue'))->toBe(TenantQueue::CENTRAL)
        ->and(Queue::connection())->toBeInstanceOf(OtsRedisQueue::class);
});

it('keeps the whole queue key under the test keyspace prefix', function (): void {
    // The deployment prefix and the tenant segment, both, in one literal string.
    resolveQueueBeforeAnyTenant();

    makeQueueProbeTenantCurrent(queueProbeTenant(7));

    dispatch(new TenantProbeJob('marker-tenant-7-end'));

    $keys = Redis::connection()->command('keys', ['*']);

    expect($keys)->toBeArray()
        ->and($keys)->toContain(TestRedisKeyspace::prefix().'queues:ots-t-7');
});
