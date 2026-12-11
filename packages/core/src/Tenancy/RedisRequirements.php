<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use OpenTibbStack\Core\Console\MigrationLock;
use OpenTibbStack\Core\Queue\OtsRedisQueue;
use RuntimeException;

/**
 * The configuration the cache, the session and the migration lock need before
 * the application may serve anything (Phase 1 task T8).
 *
 * Decision 0002 puts Redis on the app server, and AGENTS.md rule 8 says cache
 * keys, sessions, queues and stored files are always tenant-scoped. Both are
 * satisfied by configuration, which means both can be unsatisfied by
 * configuration — and the failure is quiet. A platform left on the `database`
 * drivers puts one practice's cache entries, session and job payloads in the
 * landlord database, where another practice's request reaches them; a platform
 * on the `file` drivers works perfectly on one app server and splits in half on
 * the second. Neither looks broken.
 *
 * So this is a boot guard in the shape {@see CentralDomain} established: a
 * `RuntimeException` from `TenancyServiceProvider::boot()`, naming the
 * configuration key and the environment variable behind it.
 *
 * ## What is exempt, and what is not
 *
 * The **exemptions are the two environments** {@see RELAXED_ENVIRONMENTS}, and
 * nothing else. A developer machine and the test suite may run on any store they
 * like; `SwitchTenantCache` still refuses a store it cannot prefix, so a local
 * platform on the array store fails the moment a tenant becomes current rather
 * than leaking quietly.
 *
 * There is **no exemption for console commands, for `package:discover` or for a
 * host with no environment configured**, exactly as there is none for
 * `OTS_CENTRAL_DOMAIN`. That is deliberate and it has the same consequence,
 * already documented in `skeleton/README.md`: `composer install` ends by running
 * `package:discover`, which boots the application, so a production host must
 * have its Redis values in the real environment *before* it installs. A guard
 * that stepped aside for console processes would be a guard that lets a queue
 * worker — the one process that runs for hours and serves every tenant in turn —
 * start on a shared cache.
 *
 * One check is not relaxed anywhere, because it is not an infrastructure choice
 * but a correctness one: **the lock store must be a Redis store with an empty
 * prefix of its own**, so the migration lock resolves to the same Redis key on
 * every app server. See {@see MigrationLock}.
 *
 * ## Which Redis driver the queue has to have
 *
 * The cache and the session are checked against Laravel's own `redis` driver.
 * The queue is not: it is checked against {@see OtsRedisQueue::DRIVER}, the
 * `ots-redis` driver the skeleton's `config/queue.php` ships. Laravel's `redis`
 * queue driver would put every practice's jobs on one Redis list, which is the
 * isolation `OtsRedisQueue` exists to provide (task T9, AGENTS.md rule 8), so
 * accepting it here would let a platform boot on a queue this guard is supposed
 * to refuse. `queue.default` still names the *connection* `redis`, which is why
 * the refusal still says `QUEUE_CONNECTION=redis`.
 *
 * ## What this guard does and does not promise
 *
 * It settles **where** the cache, the session and the queue live. Who can read
 * them is the switch-tenant tasks' job: {@see SwitchTenantCache} for the cache
 * and {@see SwitchTenantSession} for the session — two tasks, because the
 * session handler holds its own copy of the cache store — and task T9 for the
 * queue, which is why `session.driver=redis` here is necessary for isolation but
 * not sufficient on its own.
 *
 * Internal (decision 0014 section 3).
 */
final class RedisRequirements
{
    /**
     * The environments the driver requirements are relaxed in.
     *
     * @var list<string>
     */
    public const array RELAXED_ENVIRONMENTS = ['local', 'testing'];

    /**
     * The configuration keys this guard reads, named in its failures so an
     * operator is told what to set.
     */
    public const string CACHE_KEY = 'cache.default';

    public const string SESSION_KEY = 'session.driver';

    public const string QUEUE_KEY = 'queue.default';

    public const string REDIS_PREFIX_KEY = 'database.redis.options.prefix';

    private function __construct() {}

    /**
     * Check the configuration, or throw.
     *
     * @param  string  $environment  The application environment.
     *
     * @throws RuntimeException when the application must not serve on this
     *                          configuration.
     */
    public static function assert(string $environment, ConfigRepository $config): void
    {
        self::assertLockStoreIsUnprefixedRedis($config);

        if (in_array($environment, self::RELAXED_ENVIRONMENTS, true)) {
            return;
        }

        self::assertDriver($config, self::CACHE_KEY, 'cache.stores.%s.driver', 'CACHE_STORE', 'redis');
        self::assertDriver(
            $config,
            self::QUEUE_KEY,
            'queue.connections.%s.driver',
            'QUEUE_CONNECTION',
            OtsRedisQueue::DRIVER,
        );

        if ($config->get(self::SESSION_KEY) !== 'redis') {
            throw self::refuse(sprintf(
                'Configuration [%s] is [%s], not [redis]. Set SESSION_DRIVER=redis',
                self::SESSION_KEY,
                self::describe($config->get(self::SESSION_KEY)),
            ));
        }

        $host = $config->get('database.redis.'.MigrationLock::CONNECTION.'.host');

        if (! is_string($host) || $host === '') {
            throw self::refuse(
                'Configuration [database.redis.'.MigrationLock::CONNECTION.'.host] is not set. Set REDIS_HOST',
            );
        }

        $prefix = $config->get(self::REDIS_PREFIX_KEY);

        if (! is_string($prefix) || $prefix === '') {
            throw self::refuse(sprintf(
                'Configuration [%s] is not set. Set REDIS_PREFIX, to the same value on every app server: it is part '
                .'of the platform-wide migration lock key, so two app servers that disagree about it do not share a '
                .'lock (Phase 1 task T8)',
                self::REDIS_PREFIX_KEY,
            ));
        }
    }

    /**
     * The store or connection named by $key resolves to the required driver.
     *
     * @param  string  $template  A sprintf pattern for the driver key, filled
     *                            with the configured name.
     * @param  string  $driver  The driver that store or connection must have.
     *                          Redis for the cache; for the queue the OTS
     *                          driver, not Laravel's — see the class docblock.
     */
    private static function assertDriver(
        ConfigRepository $config,
        string $key,
        string $template,
        string $variable,
        string $driver,
    ): void {
        $name = $config->get($key);

        if (! is_string($name) || $name === '') {
            throw self::refuse(sprintf('Configuration [%s] names nothing. Set %s=redis', $key, $variable));
        }

        $configured = $config->get(sprintf($template, $name));

        if ($configured !== $driver) {
            throw self::refuse(sprintf(
                'Configuration [%s] is [%s], whose driver is [%s], not [%s]. Set %s=redis',
                $key,
                $name,
                self::describe($configured),
                $driver,
                $variable,
            ));
        }
    }

    /**
     * The lock store is a Redis store whose prefix is empty.
     *
     * Not relaxed in any environment: the tests read the lock key off the real
     * server, and a prefix here would make the key differ between a run with a
     * tenant current and one without.
     */
    private static function assertLockStoreIsUnprefixedRedis(ConfigRepository $config): void
    {
        $store = $config->get('cache.stores.'.MigrationLock::STORE);

        if (! is_array($store)) {
            throw self::refuse(sprintf(
                'The cache store [%s] is not declared in config/cache.php. The mandatory migration lock lives there '
                .'and nowhere else (Phase 1 task T8)',
                MigrationLock::STORE,
            ));
        }

        if (($store['driver'] ?? null) !== 'redis') {
            throw self::refuse(sprintf(
                'The cache store [%s] has driver [%s], not [redis]. A migration lock on any other store is per app '
                .'server, which is the defect Phase 1 task T8 closed',
                MigrationLock::STORE,
                self::describe($store['driver'] ?? null),
            ));
        }

        if (($store['prefix'] ?? null) !== '') {
            throw self::refuse(sprintf(
                'The cache store [%s] must declare an empty prefix. Without one it inherits cache.prefix, which is '
                .'derived from APP_NAME, so two app servers can compute two different lock keys and both migrate',
                MigrationLock::STORE,
            ));
        }
    }

    /**
     * A configured value as it can safely appear in a message: a driver or store
     * name, or its type. Never a host, a password or a URL.
     */
    private static function describe(mixed $value): string
    {
        return is_string($value) ? $value : get_debug_type($value);
    }

    private static function refuse(string $reason): RuntimeException
    {
        return new RuntimeException(sprintf(
            'OTS refuses to boot: %s. The cache, the session and the queue are Redis on the app server (decision '
            .'0002), because the file drivers are per app server and the database drivers put one practice\'s data '
            .'in the landlord database where another practice\'s request reaches it (AGENTS.md rule 8). This guard '
            .'is relaxed in the %s environments only.',
            $reason,
            implode(' and ', self::RELAXED_ENVIRONMENTS),
        ));
    }
}
