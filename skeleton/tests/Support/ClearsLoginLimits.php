<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\Redis;
use OpenTibbStack\Core\Console\MigrationLock;
use OpenTibbStack\Core\Identity\AttemptCounter;
use OpenTibbStack\Core\Identity\AttemptLadder;

/**
 * Clears the wait ladders a previous test charged (Phase 2 task T18).
 *
 * The ladders live in Redis and outlive a test by a day
 * ({@see AttemptLadder::LIFETIME_SECONDS}), while
 * `RefreshDatabase` and `RollsBackLandlordRows` restart identity ids at 1. So two
 * tests in one file that both sign in as "identity 1" share a ladder unless
 * something clears it, and the second one fails for a reason that has nothing to
 * do with what it is testing.
 *
 * This is litter removal, exactly as {@see ClearsMigrationLocks} is, and it is
 * limited the same way:
 *
 *  - it removes **only** keys under {@see AttemptCounter::KEY_PREFIX}, found with
 *    `SCAN` and deleted by name. Never `KEYS`, and never `FLUSHDB` or `FLUSHALL`
 *    (`skeleton/phpunit.xml` says no test runs either);
 *  - it refuses outside the **testing** environment;
 *  - it refuses unless the Redis client prefix is the suite's own, so every key
 *    it removes is in the test keyspace and a developer's running platform is out
 *    of reach by construction. Both checks live in {@see TestRedisKeyspace}.
 *
 * It is test-side only. Nothing in the core package has a branch for the testing
 * environment: an attempt is charged the same way everywhere.
 */
trait ClearsLoginLimits
{
    /**
     * Remove every wait ladder, every enrolment ladder and every ceiling.
     */
    protected function clearLoginLimits(): void
    {
        $prefix = TestRedisKeyspace::prefix();

        $connection = Redis::connection(MigrationLock::CONNECTION);

        $pattern = $prefix.AttemptCounter::KEY_PREFIX.'*';
        $cursor = '0';

        do {
            // The client applies the prefix to keys it is given and returns them
            // with the prefix still attached, so the pattern carries it and the
            // names that come back are passed to `del` with it stripped — the
            // division MigrationLock::fullKey() already documents.
            $answer = $connection->command('scan', [$cursor, ['match' => $pattern, 'count' => 500]]);

            if (! is_array($answer) || count($answer) !== 2) {
                return;
            }

            [$cursor, $keys] = $answer;

            $cursor = (string) $cursor;

            if (is_array($keys) && $keys !== []) {
                foreach ($keys as $key) {
                    if (! is_string($key) || ! str_starts_with($key, $prefix)) {
                        continue;
                    }

                    $connection->command('del', [substr($key, strlen($prefix))]);
                }
            }
        } while ($cursor !== '0');
    }
}
