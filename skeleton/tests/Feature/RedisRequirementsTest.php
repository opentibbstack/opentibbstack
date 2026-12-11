<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use OpenTibbStack\Core\Console\MigrationLock;
use OpenTibbStack\Core\Queue\OtsRedisQueue;
use OpenTibbStack\Core\Tenancy\RedisRequirements;

/*
 * The Redis boot guard (Phase 1 task T8).
 *
 * No Redis and no application boot: the guard is a function of configuration,
 * so it is checked against configuration, one wrong value at a time. The live
 * wiring — that TenancyServiceProvider::boot() actually calls it — is proved by
 * the suite booting at all, since every test in `tests/Feature` boots the
 * application with the real provider.
 *
 * Shape and exemptions are deliberately the same as the central domain guard
 * (`CentralDomain`): a RuntimeException from boot, naming the key and the
 * environment variable. The exemptions are the two relaxed environments and
 * nothing else — no exemption for console commands, for `package:discover` or
 * for a host with no environment configured, because the queue worker and the
 * migration commands need these values exactly as much as a request does.
 */

/**
 * One of the skeleton's own configuration files, as shipped.
 *
 * Loaded rather than copied. A hand-written stand-in is how this suite missed
 * that `config/queue.php` ships the `ots-redis` driver while the guard demanded
 * `redis`: the stand-in said `redis` and agreed with the guard, and the only
 * test that passed the real configuration ran in a relaxed environment, where
 * the driver checks do not run at all.
 *
 * @return array<array-key, mixed>
 */
function shippedConfig(string $name): array
{
    /** @var mixed $values */
    $values = require base_path('config/'.$name.'.php');

    if (! is_array($values)) {
        throw new RuntimeException('config/'.$name.'.php did not return an array.');
    }

    return $values;
}

/**
 * The shipped configuration, with the values an operator supplies on a
 * production host filled in. Everything else — the store map, the connection
 * map, the drivers — is exactly what the skeleton ships, so this cannot drift
 * from it again.
 */
function goodRedisConfig(): Repository
{
    $config = new Repository([
        'cache' => shippedConfig('cache'),
        'session' => shippedConfig('session'),
        'queue' => shippedConfig('queue'),
        'database' => shippedConfig('database'),
    ]);

    // Set here rather than trusted from the environment: these five come from
    // the host's own environment, which under the test runner is the test
    // runner's. The drivers they point at are the shipped ones.
    $config->set('cache.default', 'redis');
    $config->set('session.driver', 'redis');
    $config->set('queue.default', 'redis');
    $config->set('database.redis.options.prefix', 'ots-production:');
    $config->set('database.redis.'.MigrationLock::CONNECTION.'.host', '10.0.0.2');

    return $config;
}

it('accepts the shipped configuration in production', function (): void {
    RedisRequirements::assert('production', goodRedisConfig());

    // Reached only when nothing threw. The shipped queue connection carries the
    // OTS driver, which is what this asserts the guard accepts.
    expect(config('queue.connections.redis.driver'))->toBe(OtsRedisQueue::DRIVER);
});

it('refuses Laravel\'s own redis queue driver in production', function (): void {
    // Laravel's `redis` driver puts every practice's jobs on one Redis list.
    // OtsRedisQueue is what makes the queue tenant-scoped (AGENTS.md rule 8),
    // so the guard requires its driver and not merely "some Redis".
    $config = goodRedisConfig();
    $config->set('queue.connections.redis.driver', 'redis');

    expect(static fn () => RedisRequirements::assert('production', $config))
        ->toThrow(RuntimeException::class, 'not ['.OtsRedisQueue::DRIVER.']');
});

it('accepts the suite\'s own configuration, in both relaxed environments', function (string $environment): void {
    RedisRequirements::assert($environment, app('config'));

    expect(RedisRequirements::RELAXED_ENVIRONMENTS)->toContain($environment);
})->with(['local', 'testing']);

it('refuses a non-Redis cache store outside the relaxed environments', function (): void {
    $config = goodRedisConfig();
    $config->set('cache.default', 'file');
    $config->set('cache.stores.file', ['driver' => 'file']);

    expect(static fn () => RedisRequirements::assert('production', $config))
        ->toThrow(RuntimeException::class, 'CACHE_STORE=redis');
});

it('refuses a non-Redis session driver outside the relaxed environments', function (): void {
    $config = goodRedisConfig();
    $config->set('session.driver', 'file');

    expect(static fn () => RedisRequirements::assert('production', $config))
        ->toThrow(RuntimeException::class, 'SESSION_DRIVER=redis');
});

it('refuses the database queue connection outside the relaxed environments', function (): void {
    $config = goodRedisConfig();
    $config->set('queue.default', 'database');
    $config->set('queue.connections.database', ['driver' => 'database']);

    expect(static fn () => RedisRequirements::assert('production', $config))
        ->toThrow(RuntimeException::class, 'QUEUE_CONNECTION=redis');
});

it('refuses a missing Redis host outside the relaxed environments', function (): void {
    $config = goodRedisConfig();
    $config->set('database.redis.default.host', null);

    expect(static fn () => RedisRequirements::assert('production', $config))
        ->toThrow(RuntimeException::class, 'REDIS_HOST');
});

it('refuses a missing Redis prefix outside the relaxed environments', function (): void {
    // It is part of the platform-wide lock key, so two app servers that
    // disagree about it do not share a lock.
    $config = goodRedisConfig();
    $config->set('database.redis.options.prefix', null);

    expect(static fn () => RedisRequirements::assert('production', $config))
        ->toThrow(RuntimeException::class, 'REDIS_PREFIX');
});

it('relaxes every one of those in local and testing', function (string $environment): void {
    $config = goodRedisConfig();
    $config->set('cache.default', 'file');
    $config->set('cache.stores.file', ['driver' => 'file']);
    $config->set('session.driver', 'file');
    $config->set('queue.default', 'sync');
    $config->set('queue.connections.sync', ['driver' => 'sync']);
    $config->set('database.redis.default.host', null);
    $config->set('database.redis.options.prefix', null);

    RedisRequirements::assert($environment, $config);

    expect(true)->toBeTrue();
})->with(['local', 'testing']);

it('refuses a lock store that is missing, is not Redis, or carries a prefix', function (string $environment): void {
    $missing = goodRedisConfig();
    $missing->set('cache.stores.'.MigrationLock::STORE, null);

    $notRedis = goodRedisConfig();
    $notRedis->set('cache.stores.'.MigrationLock::STORE, ['driver' => 'file']);

    $prefixed = goodRedisConfig();
    $prefixed->set('cache.stores.'.MigrationLock::STORE.'.prefix', 'ots:');

    expect(static fn () => RedisRequirements::assert($environment, $missing))
        ->toThrow(RuntimeException::class, 'not declared in config/cache.php')
        ->and(static fn () => RedisRequirements::assert($environment, $notRedis))
        ->toThrow(RuntimeException::class, 'per app server')
        ->and(static fn () => RedisRequirements::assert($environment, $prefixed))
        ->toThrow(RuntimeException::class, 'empty prefix');
})->with(['production', 'local', 'testing']);

it('names no credential, host or password in a refusal', function (): void {
    $config = goodRedisConfig();
    $config->set('cache.default', 'file');
    $config->set('cache.stores.file', ['driver' => 'file']);

    try {
        RedisRequirements::assert('production', $config);
    } catch (RuntimeException $exception) {
        // AGENTS.md rule 12: a refusal names what to set, never the values
        // configured for the connection.
        expect($exception->getMessage())->not->toContain('10.0.0.2')
            ->and($exception->getMessage())->toContain('CACHE_STORE');

        return;
    }

    $this->fail('The guard accepted a file cache store in production.');
});
