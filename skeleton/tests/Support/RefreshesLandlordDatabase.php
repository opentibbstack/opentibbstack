<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Console\LandlordMigrations;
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
 * Phase 1 task T7 replaces this with the full tenant-isolation harness, which
 * also builds tenant databases. Until then this covers the landlord side only,
 * and it is deliberately blunt: drop every table, migrate from scratch.
 */
trait RefreshesLandlordDatabase
{
    protected function setUpRefreshesLandlordDatabase(): void
    {
        $this->guardLandlordTestDatabase();

        Schema::connection(LandlordMigrations::CONNECTION)->dropAllTables();

        $exitCode = Artisan::call('ots:migrate-landlord', ['--force' => true]);

        if ($exitCode !== 0) {
            throw new RuntimeException(
                "Refusing to continue: ots:migrate-landlord exited with [{$exitCode}].",
            );
        }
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
