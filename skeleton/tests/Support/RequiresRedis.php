<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * A test that cannot run without a real Redis says so here (Phase 1 task T8).
 *
 * The cache, the session and the mandatory migration lock are Redis in OTS
 * (decision 0002), so proving any of the three needs the real server. There are
 * two ways to handle a missing one and only one of them is allowed:
 *
 *  - **Skip the test.** Forbidden. A skipped check reports isolation and a lock
 *    that were never proved, and reports it the same way it reports a test
 *    nobody wrote (AGENTS.md rule 27).
 *  - **Fail, in one sentence that says what to start.** This trait.
 *
 * So the suite has a hard dependency on a running Redis, which is deliberate
 * and is documented in `skeleton/README.md` and in the CI workflow.
 */
trait RequiresRedis
{
    /**
     * Fail the test unless Redis answers.
     *
     * Called explicitly from a `beforeEach`, not from a `setUp` hook, so the
     * failure belongs to the test that needed Redis rather than to the harness.
     */
    protected function requireRedis(): void
    {
        try {
            Redis::connection()->command('ping');
        } catch (Throwable $exception) {
            $this->fail(sprintf(
                'This test needs a running Redis at %s:%s and could not reach it (%s). It is not skipped: the '
                .'cache, the session and the mandatory migration lock are Redis in OTS (Phase 1 task T8), so a '
                .'suite that skipped this would report isolation and a lock it never proved (AGENTS.md rule 27). '
                .'Start Redis and run the check again.',
                (string) config('database.redis.default.host'),
                (string) config('database.redis.default.port'),
                $exception::class,
            ));
        }
    }

    /**
     * The `redis_version` the test is running against, from the read-only
     * `INFO server` command.
     *
     * Reported rather than asserted on: OTS needs nothing newer than Redis
     * 5.0, and a test that pinned a version would fail on a platform that is
     * perfectly supported.
     */
    protected function redisVersion(): string
    {
        $info = Redis::connection()->command('info', ['server']);

        if (! is_array($info)) {
            return 'unknown';
        }

        $server = $info['Server'] ?? $info;

        $version = is_array($server) ? ($server['redis_version'] ?? null) : null;

        return is_string($version) ? $version : 'unknown';
    }
}
