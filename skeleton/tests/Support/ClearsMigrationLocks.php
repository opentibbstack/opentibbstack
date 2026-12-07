<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\Redis;
use OpenTibbStack\Core\Console\MigrationLock;

/**
 * Clears a migration lock a crashed test left behind (Phase 1 task T8).
 *
 * The lock is mandatory and carries a TTL of 900 seconds by default, which is
 * the right answer for a platform — a crashed deployment unblocks itself — and
 * the wrong one for a test suite: one test killed with Ctrl-C while
 * `ots:migrate-landlord` held the lock would fail every later run for fifteen
 * minutes, and the failure would look like the lock working rather than like
 * litter.
 *
 * So the two migration lock keys, and nothing else, are removed before a test
 * takes them. Three limits make that safe:
 *
 *  - it deletes **exactly the two keys** {@see MigrationLock::KEY_TENANTS} and
 *    {@see MigrationLock::KEY_LANDLORD}, by name. No pattern, no `SCAN`, and
 *    never `FLUSHDB` or `FLUSHALL`.
 *  - it refuses outside the **testing** environment.
 *  - it refuses unless the Redis client prefix is the suite's own, so the keys
 *    it removes are in the test keyspace. A developer's running platform uses
 *    another prefix and is out of reach by construction. Both checks live in
 *    {@see TestRedisKeyspace}.
 *
 * This is test-side only. Neither command and no class in the core package has
 * a branch for the testing environment: production code takes the lock the same
 * way everywhere.
 */
trait ClearsMigrationLocks
{
    /**
     * Remove both migration lock keys, if they are there.
     */
    protected function clearMigrationLocks(): void
    {
        TestRedisKeyspace::prefix();

        // Unprefixed names: the client applies the test prefix itself, which is
        // the same path the lock takes when a command acquires it.
        Redis::connection(MigrationLock::CONNECTION)->command('del', [
            MigrationLock::KEY_TENANTS,
            MigrationLock::KEY_LANDLORD,
        ]);
    }
}
