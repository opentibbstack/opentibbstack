<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Console;

use Illuminate\Cache\CacheManager;
use Illuminate\Cache\Lock;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use OpenTibbStack\Core\Tenancy\SwitchTenantCache;
use RuntimeException;
use Throwable;

/**
 * The platform-wide lock the two migration commands hold while they run (Phase
 * 1 task T8).
 *
 * MASTERPLAN carried this forward from task T3a in these words: "The
 * platform-wide tenant migration lock is opt-in and per host (file cache
 * driver), so two app servers or a forgotten flag can migrate one tenant
 * database twice: at T8 make the lock mandatory and use Redis." This class is
 * that lock, and three things about it are the fix:
 *
 *  - **Mandatory.** There is no flag. `--isolated` and Laravel's `Isolatable`
 *    are gone from both commands, so there is no way to run without it.
 *  - **One key for the platform.** The key holds no hostname, no pid and no
 *    environment, and it lives in Redis on the app server (decision 0002), so
 *    two app servers compute the same key and the second one is refused. A file
 *    lock is a path on one machine and cannot do that.
 *  - **Fail closed.** Redis unreachable means the command refuses and exits
 *    non-zero. It never runs unlocked, in any environment. A migration run with
 *    no lock is the defect this class exists to close.
 *
 * ## Why its own cache store
 *
 * The lock sits on the store named {@see STORE}, which exists for this and
 * nothing else, with an empty prefix of its own in `config/cache.php`. Two
 * reasons, both about the key being the same everywhere:
 *
 *  - `RedisStore::lock()` builds the lock key as `$this->prefix.$name`, and
 *    {@see SwitchTenantCache} moves the *default* store's prefix with the
 *    current tenant. A lock taken on the default store would therefore have a
 *    different key depending on whether a tenant happened to be current, which
 *    is no lock at all.
 *  - `cache.prefix` defaults to a slug of `APP_NAME`. A store that inherited it
 *    would key the lock off a value an operator may well set differently on two
 *    app servers.
 *
 * What is still in front of the key is the Redis client prefix,
 * `database.redis.options.prefix` from `REDIS_PREFIX`, which predis applies to
 * every command including the `EVAL` the lock releases itself with. That value
 * is one deployment's namespace on one Redis, so `RedisRequirements` refuses to
 * boot outside local and testing unless it is set explicitly rather than derived
 * from `APP_NAME`. {@see fullKey()} is the literal key that ends up in Redis,
 * and the README's stale-lock instructions use exactly that string.
 *
 * ## Owner, TTL and what a crash leaves behind
 *
 * The lock value is an owner token — host, pid and eight random bytes — so a
 * recycled pid on the same host cannot release or extend a lock it does not
 * hold, and so a refusal can name the run that is holding it. Release and
 * refresh are both owner-checked by Laravel's own `RedisLock`, which compares
 * the token before it acts.
 *
 * The TTL is what makes a crashed run recoverable without an operator: the key
 * expires and the next run takes it. It must therefore be longer than the
 * longest single tenant migration, because the lock is only refreshed between
 * tenants — see {@see ttl()}.
 *
 * Internal (decision 0014 section 3).
 */
final class MigrationLock
{
    /**
     * The cache store the lock lives on. Configured in `config/cache.php` with
     * an empty prefix, and used for nothing else.
     */
    public const string STORE = 'ots_locks';

    /**
     * The lock name `ots:migrate-tenants` holds.
     */
    public const string KEY_TENANTS = 'ots:lock:migrate-tenants';

    /**
     * The lock name `ots:migrate-landlord` holds.
     *
     * A second key rather than one shared one: the two commands write to
     * different databases, so a tenant run that takes an hour has no reason to
     * block a landlord deployment. What must not happen is two runs of the
     * *same* command, and that is what each key stops.
     */
    public const string KEY_LANDLORD = 'ots:lock:migrate-landlord';

    /**
     * How long the lock lives when nothing is configured, in seconds.
     */
    public const int DEFAULT_TTL = 900;

    /**
     * The clamp on a configured TTL, in seconds.
     *
     * Below the floor a slow single migration outlives its own lock on a healthy
     * run. Above the ceiling a crashed run wedges every deployment for too long
     * to wait out, and an operator reaches for the manual `DEL` the README
     * documents, which is the path with the sharp edge.
     */
    public const int MIN_TTL = 60;

    public const int MAX_TTL = 3600;

    /**
     * The configuration key holding the TTL, and the environment variable behind
     * it.
     */
    public const string TTL_CONFIG_KEY = 'ots.migration_lock_ttl';

    public const string TTL_ENV_KEY = 'OTS_MIGRATION_LOCK_TTL';

    /**
     * The Redis connection the lock store uses, named here because
     * {@see holder()} reads the key back on it.
     */
    public const string CONNECTION = 'default';

    public function __construct(
        private readonly CacheManager $cache,
        private readonly ConfigRepository $config,
        private readonly RedisFactory $redis,
    ) {}

    /**
     * The TTL in force, clamped to {@see MIN_TTL}..{@see MAX_TTL}.
     *
     * The TTL has to exceed the longest single tenant migration. The lock is
     * refreshed between tenants, not during one, so a migration that takes
     * longer than the whole TTL loses the lock while it is still running — the
     * run then stops at the next tenant and exits non-zero, which is safe but is
     * a run an operator has to repeat. A platform with one very slow migration
     * raises this value before it deploys it.
     */
    public function ttl(): int
    {
        $configured = $this->config->get(self::TTL_CONFIG_KEY);

        if ($configured === null || $configured === '') {
            return self::DEFAULT_TTL;
        }

        if (! is_int($configured) && ! (is_string($configured) && preg_match('/\A[0-9]+\z/D', $configured) === 1)) {
            throw new RuntimeException(sprintf(
                'Configuration [%s], from environment variable [%s], must be a whole number of seconds.',
                self::TTL_CONFIG_KEY,
                self::TTL_ENV_KEY,
            ));
        }

        $seconds = (int) $configured;

        return max(self::MIN_TTL, min(self::MAX_TTL, $seconds));
    }

    /**
     * The literal key in Redis for one lock name, client prefix included.
     *
     * The string an operator passes to `DEL`, and the string the tests read back
     * off the server. Deliberately not assembled anywhere else.
     */
    public function fullKey(string $name): string
    {
        $prefix = $this->config->get('database.redis.options.prefix');

        return (is_string($prefix) ? $prefix : '').$name;
    }

    /**
     * An owner token for this process.
     *
     * Host and pid so a refusal can name the run that is holding the lock; eight
     * random bytes so a pid reused on the same host is not mistaken for the same
     * run. No credential and nothing personal (AGENTS.md rules 11 and 12).
     */
    public function newOwner(): string
    {
        $host = gethostname();

        return ($host === false ? 'unknown-host' : $host).':'.getmypid().':'.bin2hex(random_bytes(8));
    }

    /**
     * Take the lock, or return null when another run holds it.
     *
     * @throws RuntimeException when the lock store is misconfigured, or Redis
     *                          cannot be reached. Never returns in that case:
     *                          the caller must refuse to run.
     */
    public function take(string $name, ?string $owner = null): ?Lock
    {
        $lock = $this->store()->lock($name, $this->ttl(), $owner ?? $this->newOwner());

        if (! $lock instanceof Lock) {
            // Unreachable with the Redis store, which returns a RedisLock. It is
            // checked because refreshing the lock needs the concrete class:
            // Illuminate\Contracts\Cache\Lock does not declare refresh().
            throw new RuntimeException(sprintf(
                'The cache store [%s] returned a [%s], which cannot be refreshed, so a migration run could not hold '
                .'the lock for its whole length.',
                self::STORE,
                get_debug_type($lock),
            ));
        }

        try {
            $taken = $lock->get();
        } catch (Throwable $exception) {
            // Rethrown as our own message rather than reported here: the caller
            // decides what to print, and a driver exception can carry the
            // connection details (AGENTS.md rule 12). The original is kept as
            // the previous exception for the application log.
            throw new RuntimeException(sprintf(
                'The migration lock [%s] could not be taken, so nothing was migrated.',
                $this->fullKey($name),
            ), 0, $exception);
        }

        // Compared rather than cast: Lock::get() is documented as mixed, because
        // it returns whatever a callback returned when it is given one. This
        // call gives it none, so anything but true is "not acquired".
        return $taken === true ? $lock : null;
    }

    /**
     * Who holds a lock right now, and for how much longer.
     *
     * Read on the lock's own Redis connection rather than through the cache
     * repository: the value is a bare owner token, and the cache store would try
     * to unserialize it. The name is passed unprefixed because the client
     * applies {@see fullKey()}'s prefix itself.
     *
     * @return array{owner: string|null, expires_in: int|null} `expires_in` is
     *                                                         null when the key
     *                                                         has no TTL or is
     *                                                         already gone.
     */
    public function holder(string $name): array
    {
        $connection = $this->redis->connection(self::CONNECTION);

        $owner = $connection->command('get', [$name]);
        $ttl = $connection->command('ttl', [$name]);

        return [
            'owner' => is_string($owner) && $owner !== '' ? $owner : null,
            'expires_in' => is_int($ttl) && $ttl >= 0 ? $ttl : null,
        ];
    }

    /**
     * The Redis store the lock lives on.
     *
     * @throws RuntimeException when the store is missing or is not a Redis
     *                          store. Either way the command refuses: a lock on
     *                          a file or array store is the per-host lock this
     *                          task replaced.
     */
    private function store(): RedisStore
    {
        try {
            $repository = $this->cache->store(self::STORE);
        } catch (Throwable $exception) {
            throw new RuntimeException(sprintf(
                'The cache store [%s] is not configured, so the mandatory migration lock has nowhere to live. It is '
                .'declared in config/cache.php (Phase 1 task T8).',
                self::STORE,
            ), 0, $exception);
        }

        $store = $repository instanceof CacheRepository ? $repository->getStore() : null;

        if (! $store instanceof RedisStore) {
            throw new RuntimeException(sprintf(
                'The cache store [%s] is a [%s], not a Redis store. The migration lock must be platform-wide, and a '
                .'lock on any other store is per app server, which is the defect Phase 1 task T8 closed.',
                self::STORE,
                $store === null ? get_debug_type($repository) : $store::class,
            ));
        }

        return $store;
    }
}
