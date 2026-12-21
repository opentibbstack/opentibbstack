<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use OpenTibbStack\Core\Console\MigrationLock;
use Tests\Support\ClearsMigrationLocks;
use Tests\Support\RefreshesLandlordDatabase;
use Tests\Support\RequiresRedis;
use Tests\Support\UsesFixtureTenantMigrations;

/*
 * Redis unreachable refuses the run (Phase 1 task T8).
 *
 * The lock is mandatory, so the only honest thing to do when it cannot be taken
 * is to refuse: a migration run with no lock is the defect the lock closed, and
 * "Redis is down" is not a reason to re-open it. There is no fallback store, no
 * flag and no environment in which it is skipped.
 *
 * ## How Redis is taken away
 *
 * By pointing the lock's own Redis connection at a port nothing listens on, for
 * the duration of one test, and purging the resolved connection so the new
 * address is used. The developer's Redis server is never stopped, never
 * reconfigured and never written to by this file.
 *
 * The important assertion is the last one in each test: **no migration ran**.
 * An exit code alone would not tell a refusal from a run that failed afterwards.
 */

uses(
    RefreshesLandlordDatabase::class,
    ClearsMigrationLocks::class,
    RequiresRedis::class,
    UsesFixtureTenantMigrations::class,
);

beforeEach(function (): void {
    // Redis has to be up for the landlord refresh that has just run; this is
    // about what happens when it goes away afterwards.
    $this->requireRedis();
    $this->clearMigrationLocks();
});

afterEach(function (): void {
    // Each test gets a fresh application, so the broken address does not travel.
    // The resolved instances go all the same, so nothing in this test's own
    // teardown reaches the closed port.
    app()->forgetInstance('redis');
    app()->forgetInstance('redis.connection');
    Redis::clearResolvedInstance('redis');

    $this->restoreDatabasePath();
});

/**
 * Point the lock connection at a closed port and forget everything that holds
 * the old address.
 *
 * Port 1 is reserved and nothing binds it, so a connection attempt is refused
 * immediately rather than hanging for a timeout.
 *
 * Three things have to be forgotten, and the first is easy to miss: the Redis
 * manager is constructed with a **snapshot** of `database.redis`, so editing the
 * configuration and purging a connection changes nothing on its own. The
 * container binding goes, then the facade's resolved instance, then the lock
 * store — which holds the old manager — so the next acquisition builds the whole
 * chain from the edited configuration.
 */
function breakRedis(): void
{
    config([
        'database.redis.'.MigrationLock::CONNECTION.'.host' => '127.0.0.1',
        'database.redis.'.MigrationLock::CONNECTION.'.port' => 1,
        // Measured in task P2-T0d: predis waits out its default five-second
        // connect timeout here rather than taking the refusal the comment above
        // expects, which cost about four seconds a test. The port is still
        // closed and the refusal path is the same one; only the wait is capped.
        'database.redis.'.MigrationLock::CONNECTION.'.timeout' => 0.2,
    ]);

    app()->forgetInstance('redis');
    app()->forgetInstance('redis.connection');
    Redis::clearResolvedInstance('redis');

    Cache::purge(MigrationLock::STORE);
}

it('refuses ots:migrate-tenants and migrates nothing when Redis cannot be reached', function (): void {
    breakRedis();

    $exitCode = Artisan::call('ots:migrate-tenants', ['--force' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('Redis could not be reached')
        ->and($output)->toContain('The lock is mandatory')
        ->and($output)->toContain('REDIS_HOST')
        // The refusal happens before the selection, so the run never even says
        // which tenants it would have migrated.
        ->and($output)->not->toContain('Selected');
});

it('refuses ots:migrate-landlord and migrates nothing when Redis cannot be reached', function (): void {
    breakRedis();

    $exitCode = Artisan::call('ots:migrate-landlord', ['--force' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('Redis could not be reached')
        // The migrator prints a line per migration and a summary. Neither
        // appears, because the command returned before reaching it.
        ->and($output)->not->toContain('DONE');
});

it('does not reach the migrator at all when the lock cannot be taken', function (): void {
    // A real pending tenant migration in the fixture folder, so the migrator has
    // something to do if it is ever reached. The command must refuse before it
    // selects a single tenant.
    $this->useFixtureTenantMigrations();

    breakRedis();

    $exitCode = Artisan::call('ots:migrate-tenants', ['--force' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('nothing was migrated')
        ->and($output)->not->toContain('Outcome')
        ->and($output)->not->toContain('Selected');
});

it('never falls back to another store when Redis is gone', function (): void {
    breakRedis();

    // The one thing that must not happen: a lock quietly taken somewhere else.
    // Taking it throws rather than returning a lock on a file or array store.
    expect(static fn (): mixed => app(MigrationLock::class)->take(MigrationLock::KEY_TENANTS))
        ->toThrow(RuntimeException::class, 'could not be taken');
});
