<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use OpenTibbStack\Core\Models\Landlord\Tenant;
use RuntimeException;

/**
 * What a tenant's cache and session keys are prefixed with (Phase 1
 * deliverable 5, task T8).
 *
 * Cache entries and sessions live in one Redis instance on the app server
 * (decision 0002), so the only thing keeping one practice's entries away from
 * another's is the prefix every key is written under. This class is the one
 * place that decides what it is, and {@see SwitchTenantCache} is the only
 * caller: no application code composes a tenant key by hand (AGENTS.md rule 5).
 *
 * ## The trailing colon is load bearing
 *
 * Tenant 1 is `ots:t:1:` and tenant 12 is `ots:t:12:`. Without the terminator
 * the first would be a prefix of the second, and then anything that works on
 * key prefixes — a `SCAN` pattern, an operator clearing one tenant by hand, a
 * future per-tenant flush — would reach across from tenant 1 into tenant 12.
 * The same trap the isolation harness builds on purpose with its decimal-prefix
 * tenant ids (see `Tests\Isolation\CreatesIsolatedTenants`), and the same answer
 * `IsolationProbe::marker()` gives with its trailing `-end`.
 *
 * ## There is no empty prefix
 *
 * With no tenant current the prefix is {@see CENTRAL}, never the empty string.
 * An empty prefix would put central keys in the same key space a tenant writes
 * into, so a central read could see a tenant's entry and the other way round.
 * `ots:central:` cannot be produced by {@see forTenantId()}, because a tenant id
 * is digits.
 *
 * Internal (decision 0014 section 3).
 */
final class TenantCachePrefix
{
    /**
     * What every tenant prefix begins with.
     */
    public const string TENANT_PREFIX = 'ots:t:';

    /**
     * The separator that ends every prefix this class produces.
     */
    public const string TERMINATOR = ':';

    /**
     * The prefix in force when no tenant is current.
     */
    public const string CENTRAL = 'ots:central:';

    private function __construct() {}

    /**
     * The prefix for one tenant, by its primary key.
     *
     * @throws RuntimeException when the id is not a positive integer. A tenant
     *                          without an id has not been inserted yet, and a
     *                          prefix built from `0` would be the same string
     *                          for every one of them.
     */
    public static function forTenantId(int $id): string
    {
        if ($id < 1) {
            throw new RuntimeException(sprintf(
                'Refusing to build a cache prefix for tenant id [%d]: an id is a positive integer, and a prefix '
                .'shared by several tenants is not a prefix at all.',
                $id,
            ));
        }

        return self::TENANT_PREFIX.$id.self::TERMINATOR;
    }

    /**
     * The prefix for one tenant.
     *
     * The primary key, which is also what names that tenant's database and
     * MySQL account ({@see TenantNames}), so one tenant has one identity across
     * every resource. Never the subdomain, which an operator can change, and
     * never the name, which is encrypted (decision 0015).
     */
    public static function forTenant(Tenant $tenant): string
    {
        return self::forTenantId($tenant->id);
    }

    /**
     * Whether a prefix is one this class would have produced for some tenant.
     *
     * Used by the tests and by {@see SwitchTenantCache} to recognise a prefix it
     * left behind, rather than matching on the string shape in two places.
     */
    public static function isTenantPrefix(string $prefix): bool
    {
        return preg_match('/\A'.preg_quote(self::TENANT_PREFIX, '/').'[1-9][0-9]*'.self::TERMINATOR.'\z/D', $prefix) === 1;
    }
}
