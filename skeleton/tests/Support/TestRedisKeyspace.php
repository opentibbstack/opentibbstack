<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * The one place that decides whether the suite may delete a Redis key, and
 * which (Phase 1 task T8).
 *
 * The suite runs against a real Redis, which may well be a developer's own
 * Redis with their own platform's keys in it. Two traits delete keys —
 * {@see ClearsMigrationLocks} removes the two migration lock keys by name,
 * {@see ForgetsTestRedisKeys} removes what a test wrote — and both ask here
 * first, so the guard exists once rather than twice.
 *
 * A class rather than a trait because PHP does not allow a trait's constant to
 * be read through the trait, only through a class that uses it, and both traits
 * need the same suffix.
 */
final class TestRedisKeyspace
{
    /**
     * What the Redis client prefix must end in before anything is deleted.
     *
     * `phpunit.xml` sets `REDIS_PREFIX=ots-testing:`. The same discipline as the
     * `_testing` database suffix: a destructive step recognises its own
     * playground by name and refuses everything else.
     */
    public const string PREFIX_SUFFIX = '-testing:';

    private function __construct() {}

    /**
     * The suite's Redis prefix.
     *
     * @throws RuntimeException when this is not the test suite, or not talking
     *                          to the test keyspace.
     */
    public static function prefix(): string
    {
        $environment = app()->environment();

        if ($environment !== 'testing') {
            throw new RuntimeException(
                "Refusing to delete Redis keys: the environment is [{$environment}], not testing.",
            );
        }

        $prefix = config('database.redis.options.prefix');

        if (! is_string($prefix) || ! str_ends_with($prefix, self::PREFIX_SUFFIX)) {
            throw new RuntimeException(sprintf(
                'Refusing to delete Redis keys: the prefix [%s] does not end in [%s], so these keys may belong to a '
                .'running platform rather than to this suite. phpunit.xml sets REDIS_PREFIX.',
                is_string($prefix) ? $prefix : get_debug_type($prefix),
                self::PREFIX_SUFFIX,
            ));
        }

        return $prefix;
    }
}
