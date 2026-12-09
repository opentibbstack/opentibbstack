<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Queue;

use Illuminate\Contracts\Queue\Queue;
use Illuminate\Contracts\Redis\Factory as Redis;
use Illuminate\Queue\Connectors\ConnectorInterface;
use OpenTibbStack\Core\Tenancy\TenantQueue;

/**
 * Builds the OTS Redis queue (Phase 1 deliverable 5, task T9).
 *
 * The same shape as Laravel's own `RedisConnector`, returning
 * {@see OtsRedisQueue} instead of `RedisQueue`. Registered as the `ots-redis`
 * driver by `TenancyServiceProvider`, and `config/queue.php` names that driver
 * rather than `redis`.
 *
 * ## The configured queue name is forced central
 *
 * `$config['queue']` becomes the connection's `$default`. {@see OtsRedisQueue}
 * never reads it — that is the whole point of the class — but it is passed here
 * as {@see TenantQueue::CENTRAL} rather than as whatever the configuration
 * holds, for one reason: if some future code path does reach `$this->default`,
 * the worst it can do is put work on the **central** queue, where the run-time
 * gate refuses a tenant-aware job rather than running it. The alternative
 * failure direction — defaulting to a tenant's queue — would put one practice's
 * work on another's list, which nothing downstream would catch.
 *
 * So the connection fails in the safe direction by construction, and the
 * configured value is left to mean what `skeleton/README.md` says it means: what
 * a plain `queue:work` with no `--queue` reads at start.
 *
 * Internal (decision 0014 section 3).
 */
final class OtsRedisConnector implements ConnectorInterface
{
    public function __construct(private readonly Redis $redis) {}

    /**
     * @param  array<array-key, mixed>  $config
     */
    public function connect(array $config): Queue
    {
        $connection = $config['connection'] ?? 'default';
        $retryAfter = $config['retry_after'] ?? null;
        $blockFor = $config['block_for'] ?? null;
        $afterCommit = $config['after_commit'] ?? null;
        $batchSize = $config['migration_batch_size'] ?? null;

        return new OtsRedisQueue(
            $this->redis,
            TenantQueue::CENTRAL,
            is_string($connection) ? $connection : 'default',
            is_int($retryAfter) ? $retryAfter : 60,
            is_int($blockFor) ? $blockFor : null,
            $afterCommit === true,
            is_int($batchSize) ? $batchSize : -1,
        );
    }
}
