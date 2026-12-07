<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Foundation\Application;

/**
 * The one tenant migration the T3a tests run, and where it lives (Phase 1 task
 * T3a).
 *
 * `database/migrations/tenant/` is empty and stays empty: task T3a ships the
 * command that runs tenant migrations, not a migration. So the tests need a
 * migration that is real — run by the real `TenantMigrations` through the real
 * path, on the real tenant connection, as the tenant's own MySQL account — and
 * that is not a released file in the application's own migration folder.
 *
 * The answer is a fixture folder laid out like `database/`, and
 * `Application::useDatabasePath()` pointed at it for the duration of one test.
 * `TenantMigrations::path()` reads `$app->databasePath()`, so it resolves to
 * `tests/Fixtures/TenantMigrations/migrations/tenant` and the application's own
 * folder is never written to, never read from and never left with a stray file.
 *
 * {@see Tests\Support\UsesFixtureTenantMigrations} is the trait that swaps the
 * path and puts it back.
 */
final class TenantMigrationFixture
{
    /**
     * The table the fixture migration creates inside a tenant database.
     *
     * Named for what it is so it is recognisable in a tenant database, and
     * distinct from `IsolationProbe::TABLE`, which the isolation cases create
     * without a migration.
     */
    public const string TABLE = 'ots_t3a_probe';

    /**
     * The marker column. One opaque string per row, never personal or clinical
     * data (`AGENTS.md` rule 11).
     */
    public const string COLUMN = 'marker';

    /**
     * The migration's name, as the migrator records it in each tenant's own
     * `migrations` table.
     */
    public const string MIGRATION = '2026_12_07_000000_create_t3a_probe_table';

    /**
     * The fixture database path: the folder that stands in for `database/`.
     */
    public static function databasePath(Application $app): string
    {
        return $app->basePath('tests/Fixtures/TenantMigrations');
    }
}
