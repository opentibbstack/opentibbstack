<?php

declare(strict_types=1);

namespace Tests\Isolation;

use OpenTibbStack\Core\Models\Landlord\Tenant;

/**
 * The names and markers the isolation harness uses (Phase 1 task T7).
 *
 * A class rather than constants on the harness trait, because PHP does not
 * allow a trait's constants to be read through the trait: only through a class
 * that uses it. A test or a case that wants to name the probe table should not
 * have to reach it through `$this`.
 *
 * A marker is an opaque string built from a tenant's primary key. It is never
 * personal or clinical data and never a credential (AGENTS.md rule 11), so it
 * can appear in a failure message, which is the whole reason it exists: a
 * marker read on the wrong side names the tenant it leaked from.
 */
final class IsolationProbe
{
    /**
     * The table an isolation case may create inside a tenant database.
     *
     * Prefixed and named for what it is, so it is recognisable in a tenant
     * database and cannot collide with a migration from task T3a onwards. It is
     * created by the case, not by a migration, and the harness drops every
     * table in every database it created when the test ends.
     */
    public const string TABLE = 'ots_isolation_probe';

    /**
     * The marker column.
     */
    public const string COLUMN = 'marker';

    /**
     * The subdomain of the nth tenant the harness builds.
     */
    public static function subdomain(int $index): string
    {
        return 'isolation-'.$index;
    }

    /**
     * The practice name of the nth tenant the harness builds.
     *
     * `tenants.name` is classified encrypted (decision 0015), so this is a
     * made-up name and nothing is read back out of it.
     */
    public static function practiceName(int $index): string
    {
        return 'Isolation Harness Practice '.$index;
    }

    /**
     * The marker one tenant writes into every surface.
     *
     * Built from the tenant's own id, which is unique, is not a secret, and is
     * also what names that tenant's database and MySQL account.
     *
     * The trailing terminator is load bearing. The harness gives its tenants
     * ids that are decimal prefixes of one another on purpose (see
     * {@see CreatesIsolatedTenants}), so without it one tenant's marker would be
     * a substring of the next one's, and every substring assertion — the HTTP
     * `assertDontSee` among them — would report a leak that is not there.
     */
    public static function marker(Tenant $tenant): string
    {
        return 'isolation-marker-tenant-'.$tenant->getKey().'-end';
    }
}
