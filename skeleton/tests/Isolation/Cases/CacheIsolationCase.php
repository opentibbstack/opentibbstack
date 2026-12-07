<?php

declare(strict_types=1);

namespace Tests\Isolation\Cases;

use Illuminate\Support\Facades\Cache;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Tests\Isolation\IsolationCase;
use Tests\Isolation\IsolationSurface;

/**
 * Cache entries (Phase 1 acceptance check "A request on tenant A's subdomain
 * can never read tenant B's cache entries", task T8).
 *
 * Wired by `OpenTibbStack\Core\Tenancy\SwitchTenantCache`, which moves the
 * default store's key prefix to `ots:t:<id>:` while a tenant is current and to
 * `ots:central:` when none is.
 *
 * ## One key, every tenant
 *
 * Every tenant writes {@see KEY}, the same string, with no tenant anywhere in
 * it. That is what makes the read meaningful: nothing here composes a
 * tenant-specific key, so the only thing that can keep two practices apart is
 * the prefix the framework sets (AGENTS.md rule 5). A case that wrote
 * `cache-tenant-7` would prove its own arithmetic.
 *
 * The entry carries a TTL so a crashed run leaves nothing behind for long, and
 * {@see forget()} removes it by name at the end of the test — the suite never
 * flushes a Redis database and never deletes a key it did not write.
 */
final class CacheIsolationCase implements IsolationCase
{
    /**
     * The one key every tenant writes.
     */
    public const string KEY = 'ots-isolation-probe';

    /**
     * Seconds the entry lives. Long enough for a slow run, short enough that a
     * killed run does not leave it for an hour.
     */
    public const int TTL = 300;

    public function surface(): IsolationSurface
    {
        return IsolationSurface::Cache;
    }

    public function name(): string
    {
        return 'probe a cache entry on the default store';
    }

    /**
     * Nothing to prepare: a cache store needs no schema, and the store itself
     * is the application's own.
     */
    public function prepare(Tenant $tenant): void {}

    public function write(Tenant $tenant, string $marker): void
    {
        Cache::put(self::KEY, $marker, self::TTL);
    }

    public function readAll(Tenant $tenant): array
    {
        $value = Cache::get(self::KEY);

        return is_string($value) ? [$value] : [];
    }

    /**
     * With no tenant current the prefix is the central one, so the key the
     * tenants wrote is not visible: the read is not refused, it simply finds
     * nothing, which the matrix accepts. A store left on a tenant's prefix after
     * `forgetCurrent()` would answer with that tenant's marker and fail here.
     */
    public function readWithoutTenant(): array
    {
        return $this->readAll(new Tenant);
    }

    /**
     * Remove this tenant's entry. Called with the tenant current.
     */
    public function forget(): void
    {
        Cache::forget(self::KEY);
    }
}
