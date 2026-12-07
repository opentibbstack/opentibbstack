<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Removes the keys a test left in Redis, and nothing else (Phase 1 task T8).
 *
 * The suite runs against a real Redis, so it writes real keys: cache entries
 * from the isolation probe, and a session key for every HTTP test, because
 * Laravel's session handler writes one whether or not the test looks at it.
 * Those all carry a TTL and would expire on their own, but "it expires
 * eventually" is not the same as leaving the server as it was found.
 *
 * ## What it may touch
 *
 * Only the suite's own keyspace, and that is enforced rather than trusted:
 *
 *  - **no `FLUSHDB` and no `FLUSHALL`.** Both would take a developer's own
 *    platform with them, and neither can be aimed at a prefix.
 *  - **the pattern is the testing prefix.** `phpunit.xml` sets `REDIS_PREFIX` to
 *    `ots-testing:`, the client applies it to the `KEYS` pattern as it does to
 *    any key, so the listing cannot reach a key written under another prefix.
 *  - **it refuses** unless this is the test suite talking to the test keyspace;
 *    {@see TestRedisKeyspace} is the guard, shared with
 *    {@see ClearsMigrationLocks}.
 *
 * Keys are deleted by the exact names the listing returned, so nothing is
 * removed that was not there a moment earlier.
 */
trait ForgetsTestRedisKeys
{
    /**
     * The Redis connections the suite writes to: locks on one, cache and
     * sessions on the other.
     *
     * @var list<string>
     */
    private const array CONNECTIONS = ['default', 'cache'];

    /**
     * Delete every key under the testing prefix.
     *
     * Best effort by design. A test that broke its own Redis connection on
     * purpose (see `tests/Feature/MigrationLockRedisDownTest.php`) must not have
     * its result replaced by a teardown failure.
     */
    protected function forgetTestRedisKeys(): void
    {
        $prefix = TestRedisKeyspace::prefix();

        foreach (self::CONNECTIONS as $connection) {
            try {
                $keys = Redis::connection($connection)->command('keys', ['*']);

                if (! is_array($keys) || $keys === []) {
                    continue;
                }

                // The listing returns whole key names, prefix included, while
                // commands take unprefixed names — so the prefix comes off
                // before the delete, and anything that does not carry it is
                // left alone.
                $ours = [];

                foreach ($keys as $key) {
                    if (is_string($key) && str_starts_with($key, $prefix)) {
                        $ours[] = substr($key, strlen($prefix));
                    }
                }

                if ($ours !== []) {
                    Redis::connection($connection)->command('del', $ours);
                }
            } catch (Throwable) {
                // The test itself reports a Redis that cannot be reached.
            }
        }
    }
}
