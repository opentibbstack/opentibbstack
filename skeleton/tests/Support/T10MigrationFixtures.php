<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Foundation\Application;

/**
 * The tenant migrations the T10 window tests run, and where they live (Phase 1
 * task T10).
 *
 * The write gate's maintenance window permits a reviewed migration's own
 * statements and nothing else, so proving what it permits needs migrations that
 * try each kind: one that writes data with an UPDATE, one that writes data with
 * an INSERT into its own table, and one that wraps its schema change in
 * `Schema::withoutForeignKeyConstraints()`.
 *
 * Each case is its own fixture folder laid out like `database/`, swapped in by
 * {@see UsesFixtureTenantMigrations} for the duration of one test, for the
 * reasons {@see TenantMigrationFixture} gives: `database/migrations/tenant/`
 * stays empty, and a migration that only a test needs is never a released file.
 * One folder per case rather than one folder with three migrations, because a
 * run that stopped at the first refusal would never reach the others.
 *
 * Every table here holds one opaque string. No personal or clinical data, ever,
 * not even made up (`AGENTS.md` rule 11).
 */
final class T10MigrationFixtures
{
    /**
     * The fixture case that creates a table and then runs an UPDATE backfill
     * over it.
     */
    public const string BACKFILL = 'backfill';

    /**
     * The fixture case that creates a table and then INSERTs a row into it.
     */
    public const string INSERT = 'insert';

    /**
     * The fixture case that creates a table inside
     * `Schema::withoutForeignKeyConstraints()`.
     */
    public const string FOREIGN_KEYS = 'foreign-keys';

    /**
     * The fixture case that runs whatever statement {@see $statement} holds.
     *
     * For the forms of one statement the window has to decide between, where
     * writing a migration per form would mean a provisioned tenant per form.
     * MySQL's multi-table DELETE is the reason it exists: its targets sit before
     * `FROM`, so several spellings have to be refused inside the window and one
     * has to be permitted, and the gate decides each before MySQL sees it.
     */
    public const string RAW = 'raw-statement';

    /**
     * The statement the {@see RAW} case runs.
     *
     * Static because a migration takes no arguments. Set it before the run and
     * clear it afterwards; `null` makes the migration refuse to run rather than
     * quietly do nothing, so a test that forgot to set it fails.
     */
    public static ?string $statement = null;

    /**
     * Forget the statement the {@see RAW} case was given.
     */
    public static function forgetStatement(): void
    {
        self::$statement = null;
    }

    /**
     * The table each fixture migration creates inside a tenant database.
     *
     * One name for all three cases: only one of them ever runs in a test, and a
     * tenant database created for one case is dropped before the next.
     */
    public const string TABLE = 'ots_t10_migrated';

    /**
     * The marker column on it.
     */
    public const string COLUMN = 'marker';

    /**
     * The value the backfill migration writes.
     */
    public const string BACKFILLED = 'ots-t10-backfilled';

    /**
     * The value the inserting migration writes.
     */
    public const string INSERTED = 'ots-t10-inserted';

    /**
     * The migration names, as the migrator records them in each tenant's own
     * `migrations` table.
     *
     * @var array<string, string>
     */
    public const array MIGRATION = [
        self::BACKFILL => '2026_12_09_000001_backfill_t10_migrated_table',
        self::INSERT => '2026_12_09_000001_insert_into_t10_migrated_table',
        self::FOREIGN_KEYS => '2026_12_09_000001_create_t10_migrated_table_without_foreign_keys',
        self::RAW => '2026_12_10_000001_run_one_t10_statement',
    ];

    /**
     * The fixture database path for one case: the folder that stands in for
     * `database/`.
     */
    public static function databasePath(Application $app, string $case): string
    {
        return $app->basePath('tests/Fixtures/T10Migrations/'.$case);
    }
}
