<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The names the tenant-switch harness uses (Phase 1 task T5b).
 *
 * A class rather than constants on {@see CreatesTenantDatabases}, because PHP
 * does not allow a trait's constants to be read through the trait: only through
 * a class that uses it. A test that wants to name a database should not have to
 * reach it through `$this`.
 *
 * The two account passwords are deliberately not here. They are private
 * constants on the harness, which is the only code that needs them.
 */
final class TenantProbe
{
    /**
     * The two tenant databases. Named for what they are, and ending in
     * `_testing` so that every database guard in this suite recognises them as
     * throwaway.
     */
    public const string DATABASE_A = 'ots_tenant_a_testing';

    public const string DATABASE_B = 'ots_tenant_b_testing';

    /**
     * The two MySQL accounts. Within the 32-character limit and word characters
     * only, which is what the tenant connection accepts.
     */
    public const string USERNAME_A = 'ots_t_a_testing';

    public const string USERNAME_B = 'ots_t_b_testing';

    /**
     * The probe table, created inside each tenant database.
     */
    public const string TABLE = 'ots_tenant_probe';

    /**
     * The row each tenant's probe table holds, so a read can say which database
     * it actually reached.
     */
    public const string MARKER_A = 'tenant-a-record';

    public const string MARKER_B = 'tenant-b-record';
}
