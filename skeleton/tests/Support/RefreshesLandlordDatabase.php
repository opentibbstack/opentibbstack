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

        $this->landlordAuditBaseline = (int) DB::connection(LandlordMigrations::CONNECTION)
            ->table(AuditEntry::TABLE)
            ->max('id');
    }

    /**
     * A second check on top of the one in Tests\TestCase.
     *
     * This trait drops every table it can reach, so it states its own
     * requirements rather than trusting that a caller kept the base guard in
     * place.
     */
    private function guardLandlordTestDatabase(): void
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
