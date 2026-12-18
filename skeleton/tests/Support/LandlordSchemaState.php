<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * What this PHP process knows about the landlord test schema (task P2-T0c).
 *
 * The landlord schema used to be dropped and migrated again before every test
 * that touches it — 499 times in a full run, which is most of the suite's
 * wall time and which grows by about a minute with every landlord migration
 * added. The schema is now built once per process and the rows are cleaned per
 * test instead. This class is the process-wide memory that makes "once" mean
 * once.
 *
 * It is a class rather than static properties on a trait on purpose: a trait's
 * statics are copied into every composing class, and Pest composes one class
 * per test file, so a trait-held flag would be per file and the dirty flag
 * below would not travel between files at all.
 *
 * Nothing here touches the database. The decisions it records are:
 *
 *  - **verified**: the migration file names that were proven to be the rows of
 *    the landlord `migrations` table. Null means "this process has not looked
 *    yet", which costs one SELECT, not a rebuild.
 *  - **dirty**: a test ran that is allowed to damage the schema while leaving
 *    the `migrations` rows looking correct — dropping a table and deleting its
 *    row puts the rows and the files back in agreement, and
 *    Tests\Feature\MigrateLandlordAuditTest does exactly that. Every file that
 *    keeps the full refresh marks the process dirty when it finishes, and the
 *    next use of the once-per-process path then rebuilds rather than trusting
 *    the rows.
 *  - **rebuilt**: whether this process has dropped the landlord tables yet.
 *    Added by task P2-T4, for a hole the two above cannot see. The rows of the
 *    `migrations` table say that the *schema* is current; they say nothing
 *    about the rows of every other table. A run that ends on a test which
 *    committed landlord rows — a real tenant and its `tenant.created` audit
 *    entry, which no rollback can undo — leaves those rows in the test
 *    database, and the next process trusts the schema, drops nothing, and
 *    hands its first test somebody else's data. So the first landlord contact
 *    in a process rebuilds once, whatever the rows look like.
 */
final class LandlordSchemaState
{
    /**
     * The migration file names proven present in this process, or null if this
     * process has not checked yet.
     *
     * @var list<string>|null
     */
    private static ?array $verified = null;

    /**
     * Whether a full-refresh test has run since the last rebuild.
     */
    private static bool $dirty = false;

    /**
     * Whether this process has rebuilt the landlord schema at least once.
     *
     * False at the start of every process, which is the point: a previous run
     * may have left committed rows behind, and only a rebuild is sure to be
     * reading nobody else's data.
     */
    private static bool $rebuilt = false;

    /**
     * Whether the schema can be used as it stands, for the given expected
     * migration file names.
     *
     * @param  list<string>  $expected
     */
    public static function isVerified(array $expected): bool
    {
        return ! self::$dirty && self::$verified === $expected;
    }

    /**
     * Whether the next check has to rebuild rather than read the rows.
     */
    public static function isDirty(): bool
    {
        return self::$dirty;
    }

    /**
     * Record that these migrations are the schema, and that it is clean.
     *
     * @param  list<string>  $migrations
     */
    public static function markVerified(array $migrations): void
    {
        self::$verified = $migrations;
        self::$dirty = false;
    }

    /**
     * Record that a test may have damaged the schema.
     */
    public static function markDirty(): void
    {
        self::$dirty = true;
    }

    /**
     * Whether this process has dropped the landlord tables yet.
     *
     * Read by {@see Tests\Support\RefreshesLandlordDatabase::ensureLandlordSchema()}
     * before anything else: a process that has not rebuilt cannot know whose
     * rows it is looking at.
     */
    public static function hasRebuilt(): bool
    {
        return self::$rebuilt;
    }

    /**
     * Record that this process has rebuilt the schema from nothing.
     *
     * Called only from the rebuild itself, never from the path that merely
     * verifies the `migrations` rows: verifying says the schema is current and
     * says nothing about the rows in it.
     */
    public static function markRebuilt(): void
    {
        self::$rebuilt = true;
    }

    /**
     * Forget everything, as though the process had just started.
     *
     * Used by the tests of this mechanism, which have to drive the cold path
     * without being the first test in the run.
     */
    public static function forget(): void
    {
        self::$verified = null;
        self::$dirty = false;
        self::$rebuilt = false;
    }
}
