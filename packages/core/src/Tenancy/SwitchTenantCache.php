<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use Illuminate\Cache\CacheManager;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use OpenTibbStack\Core\Console\MigrationLock;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use RuntimeException;
use Spatie\Multitenancy\Contracts\IsTenant;
use Spatie\Multitenancy\Tasks\SwitchTenantTask;

/**
 * The switch-tenant task that moves the cache to the current tenant's key space
 * (Phase 1 deliverable 5, task T8).
 *
 * The second of the five tasks AGENTS.md rule 8 calls for, after
 * {@see SwitchTenantDatabase} and alongside {@see SwitchTenantSession}. The queue
 * follows in task T9 and the file storage path in Phase 7; each lands with the
 * task that can also prove isolation for it, and this one ships with
 * `Tests\Isolation\Cases\CacheIsolationCase`.
 *
 * ## One store, one prefix, every caller covered
 *
 * It sets the prefix on the store named by `cache.default` and on nothing else.
 * That is the store every `Cache::get()` and `Cache::put()` in the application
 * reaches when no store is named, so a developer who caches something in a
 * tenant request gets a tenant-scoped key without having to remember anything
 * (AGENTS.md rule 8). The alternative — a separate `tenant` store that callers
 * have to ask for by name — leaks the moment one caller forgets.
 *
 * ## The session does not come with it
 *
 * Task T8 was planned on the reading that the Redis session handler shares this
 * store, so the session would follow the tenant for free. It does not.
 * `SessionManager::createCacheHandler()` clones the cache *repository*, and
 * `Illuminate\Cache\Repository::__clone()` does
 * `$this->store = clone $this->store`, so the session handler holds its own copy
 * of the {@see RedisStore} and never sees the prefix set here. Measured, in
 * `skeleton/tests/Feature/TenantCachePrefixTest.php`, before this paragraph was
 * written.
 *
 * The session therefore has a switch-tenant task of its own,
 * {@see SwitchTenantSession}, which sets the same prefix on the handler's copy.
 * Both are registered, and neither covers the other.
 *
 * ## It refuses rather than doing nothing
 *
 * A store that cannot be prefixed — the array store, the file store — makes this
 * task a silent no-op, and a silent no-op here is one shared cache for every
 * practice. So a default store that is not a Redis store throws, naming the
 * store and the configuration key. `RedisRequirements` already refuses to boot
 * on anything but Redis outside local and testing; this is the second of the two
 * walls, and the one that catches a developer machine.
 *
 * The lock store is refused as the default store for the same reason in reverse:
 * the migration lock must sit on a prefix nothing switches (see
 * {@see MigrationLock}).
 *
 * Internal (decision 0014 section 3), named from
 * `skeleton/config/multitenancy.php`, exactly as {@see SwitchTenantDatabase} is.
 */
final class SwitchTenantCache implements SwitchTenantTask
{
    /**
     * The configuration key naming the store this task prefixes.
     */
    public const string STORE_CONFIG_KEY = 'cache.default';

    public function __construct(
        private readonly CacheManager $cache,
        private readonly ConfigRepository $config,
    ) {}

    public function makeCurrent(IsTenant $tenant): void
    {
        if (! $tenant instanceof Tenant) {
            throw new RuntimeException(sprintf(
                'The tenant handed to %s is a [%s], not the OTS landlord tenant model, so its cache prefix cannot '
                .'be built from its primary key (decision 0003).',
                self::class,
                $tenant::class,
            ));
        }

        $this->store()->setPrefix(TenantCachePrefix::forTenant($tenant));
    }

    public function forgetCurrent(): void
    {
        // Never the empty string. A process that has forgotten its tenant — a
        // console command, a queue worker between jobs, a request on the central
        // host — writes under the central prefix, where no tenant can read it.
        $this->store()->setPrefix(TenantCachePrefix::CENTRAL);
    }

    /**
     * The Redis store behind `cache.default`.
     *
     * @throws RuntimeException when the default store is the lock store, or is
     *                          not a Redis store.
     */
    private function store(): RedisStore
    {
        $name = $this->config->get(self::STORE_CONFIG_KEY);

        if (! is_string($name) || $name === '') {
            throw new RuntimeException(sprintf(
                'Configuration [%s] does not name a cache store, so there is no store to scope to a tenant.',
                self::STORE_CONFIG_KEY,
            ));
        }

        if ($name === MigrationLock::STORE) {
            throw new RuntimeException(sprintf(
                'Configuration [%s] names the migration lock store [%s]. That store exists precisely because its '
                .'prefix never moves with a tenant, so the platform-wide migration lock resolves to the same Redis '
                .'key on every app server (Phase 1 task T8).',
                self::STORE_CONFIG_KEY,
                MigrationLock::STORE,
            ));
        }

        $repository = $this->cache->store($name);

        $store = $repository instanceof CacheRepository ? $repository->getStore() : null;

        if (! $store instanceof RedisStore) {
            throw new RuntimeException(sprintf(
                'The cache store [%s] named by [%s] is a [%s], which has no key prefix, so the cache cannot follow '
                .'a tenant and every practice would share one cache (AGENTS.md rule 8). Set CACHE_STORE=redis.',
                $name,
                self::STORE_CONFIG_KEY,
                $store === null ? get_debug_type($repository) : $store::class,
            ));
        }

        return $store;
    }
}
