<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Session\SessionManager;
use Illuminate\Session\Store as SessionStore;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use RuntimeException;
use Spatie\Multitenancy\Contracts\IsTenant;
use Spatie\Multitenancy\Tasks\SwitchTenantTask;

/**
 * The switch-tenant task that moves the session to the current tenant's key
 * space (Phase 1 deliverable 5, task T8).
 *
 * The third of the five tasks AGENTS.md rule 8 calls for, after
 * {@see SwitchTenantDatabase} and {@see SwitchTenantCache}. It carries the
 * acceptance check "A request on tenant A's subdomain can never read tenant B's
 * … session", and it ships with `Tests\Isolation\Cases\SessionIsolationCase`.
 *
 * ## Why the session needs a task of its own
 *
 * Laravel builds the Redis session handler out of the cache store, so the
 * obvious reading is that {@see SwitchTenantCache} already covers it. It does
 * not. `SessionManager::createCacheHandler()` clones the cache *repository*, and
 * `Illuminate\Cache\Repository::__clone()` does
 * `$this->store = clone $this->store`, so the handler holds **its own copy** of
 * the store and never sees the prefix the cache task sets.
 *
 * Both halves of that were measured before this class was written, with only the
 * cache task in place:
 *
 *  - **handler built before any tenant was current** (a queue worker, an Octane
 *    server): its store kept the prefix it was constructed with,
 *    `opentibbstack-cache-`, through every later switch. Tenant 12 read tenant
 *    1's payload under one session id, and so did a read with no tenant current.
 *  - **handler built while a tenant was already current** (a fresh request): the
 *    clone copied that tenant's prefix, `ots:t:1:`, and then kept it. Every
 *    later tenant in that process read and wrote inside tenant 1's session
 *    namespace.
 *
 * So the leak begins at the first switch after the handler is built, in either
 * order, and the second order is the worse one: the session namespace is pinned
 * to whichever practice happened to be first.
 *
 * ## Both orders are handled, and neither is assumed
 *
 * This task sets the prefix on the handler's own store every time a tenant
 * becomes current, so the handler built earlier is corrected on the next switch.
 * And because the task resolves the session driver, a handler that does not
 * exist yet is built here — while the tenant is current — so its clone starts
 * with the right prefix and is then maintained by this task anyway. There is no
 * ordering bet either way; `skeleton/tests/Feature/TenantCachePrefixTest.php`
 * proves both orders.
 *
 * Resolving the session driver inside a switch is cheap and has no side effect
 * on a request: the driver is memoised by `SessionManager`, so the
 * `StartSession` middleware — which runs after the tenancy middleware, pinned by
 * the middleware priority list — gets this same instance and starts it as usual.
 *
 * ## The prefix is the cache's prefix
 *
 * Deliberately the same string, from {@see TenantCachePrefix}: one tenant has one
 * identity across every resource, so its keys are recognisable wherever they
 * sit. The session and the cache share one Redis database, which is Laravel's
 * own arrangement — a session id is 40 random characters and a cache key is an
 * application name, so the two cannot collide in practice.
 *
 * On forget the prefix goes to the central one, never to the empty string: a
 * worker between jobs must not write into a key space a tenant reads.
 *
 * ## It refuses rather than doing nothing
 *
 * A session handler that is not cache-backed — file, cookie, array — cannot be
 * scoped by a prefix at all, and a task that shrugged at that would report
 * tenancy it had not applied. So it throws, naming `SESSION_DRIVER`.
 * `RedisRequirements` already refuses to boot on anything but Redis outside
 * local and testing; this is the second of the two walls, and the one that
 * catches a developer machine.
 *
 * Internal (decision 0014 section 3), named from
 * `skeleton/config/multitenancy.php`, exactly as the other two tasks are.
 */
final class SwitchTenantSession implements SwitchTenantTask
{
    /**
     * The configuration key naming the driver this task requires.
     */
    public const string DRIVER_CONFIG_KEY = 'session.driver';

    public function __construct(private readonly SessionManager $session) {}

    public function makeCurrent(IsTenant $tenant): void
    {
        if (! $tenant instanceof Tenant) {
            throw new RuntimeException(sprintf(
                'The tenant handed to %s is a [%s], not the OTS landlord tenant model, so its session prefix cannot '
                .'be built from its primary key (decision 0003).',
                self::class,
                $tenant::class,
            ));
        }

        $this->store()->setPrefix(TenantCachePrefix::forTenant($tenant));
    }

    public function forgetCurrent(): void
    {
        $this->store()->setPrefix(TenantCachePrefix::CENTRAL);
    }

    /**
     * The Redis store the session handler holds.
     *
     * Not the default cache store: that is {@see SwitchTenantCache}'s, and the
     * two are different objects, which is the whole reason this class exists.
     *
     * @throws RuntimeException when the session is not cache-backed, or its
     *                          store cannot carry a prefix.
     */
    private function store(): RedisStore
    {
        $driver = $this->session->driver();

        if (! $driver instanceof SessionStore) {
            // Unreachable through SessionManager, whose drivers are all session
            // stores. Checked because `Manager::driver()` is typed as mixed, and
            // a narrowing cast here would hide a rebound session manager rather
            // than refuse it.
            throw new RuntimeException(sprintf(
                'The session driver is a [%s], not a session store, so %s cannot reach the handler that holds its '
                .'keys.',
                get_debug_type($driver),
                self::class,
            ));
        }

        $handler = $driver->getHandler();

        if (! $handler instanceof CacheBasedSessionHandler) {
            throw new RuntimeException(sprintf(
                'The session handler is a [%s], which keeps no cache store, so the session cannot follow a tenant '
                .'and every practice would share one session key space (AGENTS.md rule 8). Set SESSION_DRIVER=redis '
                .'(configuration [%s]).',
                $handler::class,
                self::DRIVER_CONFIG_KEY,
            ));
        }

        $repository = $handler->getCache();

        $store = $repository instanceof CacheRepository ? $repository->getStore() : null;

        if (! $store instanceof RedisStore) {
            throw new RuntimeException(sprintf(
                'The session handler holds a [%s], which has no key prefix, so the session cannot follow a tenant '
                .'and every practice would share one session key space (AGENTS.md rule 8). Set SESSION_DRIVER=redis '
                .'(configuration [%s]).',
                $store === null ? get_debug_type($repository) : $store::class,
                self::DRIVER_CONFIG_KEY,
            ));
        }

        return $store;
    }
}
