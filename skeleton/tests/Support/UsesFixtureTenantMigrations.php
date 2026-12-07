<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Foundation\Application;
use RuntimeException;

/**
 * Points the application's database path at the T3a fixture folder, and puts it
 * back (Phase 1 task T3a).
 *
 * `TenantMigrations::path()` reads `$app->databasePath()`, so swapping that one
 * value is what gives the command a real tenant migration to run while
 * `database/migrations/tenant/` stays empty. Nothing in the production code
 * knows this happened: there is no test-only branch and no test hook in
 * `TenantMigrations` or in the command.
 *
 * ## Swap it after the tenants are built, not before
 *
 * `CreateTenant` runs the tenant migrations itself, so a tenant created while
 * the fixture path is active comes out already holding the fixture migration
 * and the command under test would have nothing pending. Build the tenants
 * first, then call {@see useFixtureTenantMigrations()}.
 *
 * The landlord side is deliberately not affected in practice: the landlord
 * schema is built by `RefreshesLandlordDatabase` before this runs, and no test
 * here migrates the landlord afterwards.
 */
trait UsesFixtureTenantMigrations
{
    private ?string $originalDatabasePath = null;

    /**
     * Make the fixture folder the application's database path.
     */
    protected function useFixtureTenantMigrations(): void
    {
        /** @var Application $app */
        $app = app();

        if ($this->originalDatabasePath !== null) {
            throw new RuntimeException('The database path has already been swapped by this test.');
        }

        $this->originalDatabasePath = $app->databasePath();

        $app->useDatabasePath(TenantMigrationFixture::databasePath($app));
    }

    /**
     * Put the real database path back.
     *
     * Called from the test's own cleanup rather than a `tearDown` hook, so it
     * runs in a known order next to the tenant cleanup.
     */
    protected function restoreDatabasePath(): void
    {
        if ($this->originalDatabasePath === null) {
            return;
        }

        /** @var Application $app */
        $app = app();

        $app->useDatabasePath($this->originalDatabasePath);

        $this->originalDatabasePath = null;
    }
}
