<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Database\BypassKey;
use OpenTibbStack\Core\Database\StatementPolicy;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use RuntimeException;

/**
 * Builds the landlord schema for a test, now that Laravel's migrate commands
 * are blocked.
 *
 * Laravel's RefreshDatabase trait runs `migrate:fresh`, which OTS disables: it
 * takes the default connection and the whole migrations directory, which is the
 * wrong default once migrations are split per side. This trait does the same
 * job through the OTS command, so the blocked commands never need an exception
 * carved out for tests.
 *
 * Laravel calls setUpRefreshesLandlordDatabase() automatically for any test
 * case that uses this trait.
 *
 * Dropping every table reaches the protected tables too, and the statement
 * policy refuses anything but a plain SELECT or INSERT on one (AGENTS.md rule
 * 20). This trait is one of the two places in the repository allowed to hold a
 * bypass key for that, under the test-database-refresh purpose, which permits
 * DROP and nothing else: an UPDATE or a DELETE on a protected table is refused
 * here exactly as it is anywhere else.
 *
 * Phase 1 task T7 replaces this with the full tenant-isolation harness, which
 * also builds tenant databases. Until then this covers the landlord side only,
 * and it is deliberately blunt: drop every table, migrate from scratch.
 *
 * Task P2-T0c adds a second mode. Dropping and migrating before every test cost
 * about 0.57 seconds a test with five landlord migrations, paid 499 times in a
 * full run, and about a minute more per landlord migration added. A test that
 * only needs rows does not need any of it, so
 * {@see MigratesLandlordOnce} and {@see RollsBackLandlordRows} override
 * landlordSchemaNeedsFullRefresh() and take the once-per-process path below.
 * The blunt mode stays for the files that genuinely rebuild, re-migrate or own
 * the migration lock.
 *
 * Both modes live in this file because this is the file the bypass allowlist
 * names (skeleton/tests/Architecture/BypassAllowlistTest.php): the DROP of every
 * table may be reached from here and nowhere else, so the once-per-process
 * rebuild is here too rather than in a trait of its own.
 */
trait RefreshesLandlordDatabase
{
    use ClearsMigrationLocks;

    /**
     * The highest audit entry id that existed before the test began.
     *
     * The rebuild runs ots:migrate-landlord, and a run that changes the schema
     * audits itself (task T-A2), so every test that uses this trait starts with
     * one audit entry already written. It cannot be deleted afterwards — the
     * audit log is append-only — so a test that counts or reads entries counts
     * the ones after this id.
     */
    protected int $landlordAuditBaseline = 0;

    protected function setUpRefreshesLandlordDatabase(): void
    {
        $this->guardLandlordTestDatabase();

        if ($this->landlordSchemaNeedsFullRefresh()) {
            $this->rebuildLandlordSchema();
        } else {
            $this->ensureLandlordSchema();
        }

        $this->landlordAuditBaseline = (int) DB::connection(LandlordMigrations::CONNECTION)
            ->table(AuditEntry::TABLE)
            ->max('id');
    }

    /**
     * Tell the next once-per-process check not to trust the rows.
     *
     * A file on this path may drop a table and delete its migrations row, which
     * leaves the rows and the migration files in agreement over a schema that
     * is missing a table (Tests\Feature\MigrateLandlordAuditTest does exactly
     * that). The row check below cannot see that, so the full-refresh path says
     * so on the way out instead.
     */
    protected function tearDownRefreshesLandlordDatabase(): void
    {
        if ($this->landlordSchemaNeedsFullRefresh()) {
            LandlordSchemaState::markDirty();
        }
    }

    /**
     * Whether this test case rebuilds the landlord schema before every test.
     *
     * True here, so every file that used this trait before task P2-T0c keeps
     * exactly the behaviour it had. The traits that clean up per test override
     * it.
     */
    protected function landlordSchemaNeedsFullRefresh(): bool
    {
        return true;
    }

    /**
     * Make sure the landlord schema is there and current, as cheaply as the
     * state of the process allows.
     *
     * Five outcomes, in order of cost:
     *
     *  - already verified in this process and not dirty: nothing at all, no
     *    query;
     *  - dirty, or a rebuild forced by OTS_TEST_REBUILD_LANDLORD: a full
     *    rebuild, without bothering to read the rows first;
     *  - the `migrations` rows are exactly the migration files: one SELECT, and
     *    the schema is used as it stands;
     *  - anything else — a migration added, a run killed half way through a
     *    rebuild, no `migrations` table at all: a full rebuild;
     *  - **and, before all of those, the first landlord contact in this
     *    process: a full rebuild, whatever the rows say** (task P2-T4).
     *
     * That last one closes a hole the row check cannot see. The `migrations`
     * rows say the schema is current; they say nothing about the rows in every
     * other table. A run that ends on a test which committed landlord rows — a
     * real tenant and the `tenant.created` entry beside it, neither of which a
     * rollback can undo — leaves them in `ots_testing`, and the next process
     * would read the rows, find the schema current, drop nothing and hand its
     * first test the previous run's data. That is exactly what happened on the
     * T4 branch: `AuditEntryAppendOnlyTest` and `AuditLogTest` run first, count
     * rows absolutely, and failed on one leftover tenant and one leftover audit
     * entry.
     *
     * The cost is one rebuild per process, about 0.6 seconds, and only when the
     * first landlord test of the run is on this cheap path — a full-refresh
     * test rebuilds anyway and records that it did, so nothing pays twice.
     *
     * A migration file that is edited after it has run is not detected, and
     * AGENTS.md rule 23 forbids editing a released migration. While a migration
     * is still unreleased and being worked on, set
     * `OTS_TEST_REBUILD_LANDLORD=1` for the run.
     */
    protected function ensureLandlordSchema(): void
    {
        $this->guardLandlordTestDatabase();

        $expected = $this->landlordMigrationFiles();

        // Before the row check, because the rows cannot say whose data this is.
        // See the block above.
        if (! LandlordSchemaState::hasRebuilt()) {
            $this->rebuildLandlordSchema();

            return;
        }

        if (LandlordSchemaState::isVerified($expected)) {
            return;
        }

        if (LandlordSchemaState::isDirty() || $this->landlordRebuildWasForced()) {
            $this->rebuildLandlordSchema();

            return;
        }

        if ($this->ranLandlordMigrations() === $expected) {
            LandlordSchemaState::markVerified($expected);

            return;
        }

        $this->rebuildLandlordSchema();
    }

    /**
     * Drop every table and migrate from scratch.
     *
     * This is what the trait did before every test, unchanged, and it is still
     * what a full-refresh file gets. The once-per-process path reaches it only
     * when the schema is missing, stale, dirty or forced.
     */
    protected function rebuildLandlordSchema(): void
    {
        $this->guardLandlordTestDatabase();

        app(StatementPolicy::class)->bypass(BypassKey::forTestDatabaseRefresh(), static function (): void {
            Schema::connection(LandlordMigrations::CONNECTION)->dropAllTables();
        });

        // ots:migrate-landlord holds the mandatory platform-wide lock (task
        // T8), so a test killed mid-run would leave it held for the whole TTL
        // and every later test would be refused. Both lock keys are removed by
        // name first; see ClearsMigrationLocks for the three limits on that.
        $this->clearMigrationLocks();

        // The migrate command runs under its own purpose, inside
        // LandlordMigrations::using(), so it is deliberately not inside the
        // bypass above.
        $exitCode = Artisan::call('ots:migrate-landlord', ['--force' => true]);

        if ($exitCode !== 0) {
            throw new RuntimeException(
                "Refusing to continue: ots:migrate-landlord exited with [{$exitCode}].",
            );
        }

        LandlordSchemaState::markVerified($this->landlordMigrationFiles());

        // Recorded by the rebuild itself and by nothing else: this is the only
        // path that drops the tables, and therefore the only one that can say
        // the rows belong to this process.
        LandlordSchemaState::markRebuilt();
    }

    /**
     * The landlord migration file names, sorted.
     *
     * @return list<string>
     */
    protected function landlordMigrationFiles(): array
    {
        $files = array_map(
            static fn (string $path): string => basename($path, '.php'),
            (array) glob(LandlordMigrations::path(app()).'/*.php'),
        );

        sort($files);

        return array_values($files);
    }

    /**
     * The migrations recorded as run on the landlord connection, sorted.
     *
     * Query builder, not the migration repository: no model, no event and no
     * audit write on this path.
     *
     * @return list<string>
     */
    protected function ranLandlordMigrations(): array
    {
        if (! Schema::connection(LandlordMigrations::CONNECTION)->hasTable('migrations')) {
            return [];
        }

        $ran = DB::connection(LandlordMigrations::CONNECTION)
            ->table('migrations')
            ->orderBy('migration')
            ->pluck('migration')
            ->map(static fn (mixed $name): string => (string) $name)
            ->all();

        sort($ran);

        return array_values($ran);
    }

    /**
     * Whether the developer asked for a rebuild for this run.
     *
     * Read with getenv() rather than from phpunit.xml, so it is a switch a
     * developer sets for one run and never a committed default.
     */
    protected function landlordRebuildWasForced(): bool
    {
        $forced = getenv('OTS_TEST_REBUILD_LANDLORD');

        return $forced !== false && $forced !== '' && $forced !== '0';
    }

    /**
     * A second check on top of the one in Tests\TestCase.
     *
     * This trait drops every table it can reach, so it states its own
     * requirements rather than trusting that a caller kept the base guard in
     * place. The base guard reads the *default* connection; this one reads the
     * landlord connection, which is the one that gets dropped.
     *
     * Protected rather than private since task P2-T0d, so
     * {@see CleansLandlordRows::cleanLandlordRows()} can state the same
     * requirements before it deletes a row. Every entry point on both traits
     * calls it; see Tests\Feature\LandlordRowCleanupTest for the refusal.
     */
    protected function guardLandlordTestDatabase(): void
    {
        $environment = app()->environment();

        if ($environment !== 'testing') {
            throw new RuntimeException(
                "Refusing to rebuild the landlord schema: the environment is [{$environment}], not testing.",
            );
        }

        $database = DB::connection(LandlordMigrations::CONNECTION)->getDatabaseName();

        if (! str_ends_with($database, '_testing')) {
            throw new RuntimeException(
                "Refusing to rebuild the landlord schema: database [{$database}] does not end in _testing.",
            );
        }
    }
}
