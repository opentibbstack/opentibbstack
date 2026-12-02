<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Console\LandlordMigrations;
use Tests\Support\RefreshesLandlordDatabase;

uses(RefreshesLandlordDatabase::class);

it('runs the landlord migrations on the landlord connection', function (): void {
    expect(Schema::connection(LandlordMigrations::CONNECTION)->hasTable('failed_jobs'))->toBeTrue()
        ->and(Schema::connection(LandlordMigrations::CONNECTION)->hasTable('migrations'))->toBeTrue();
});

it('records the landlord migrations, and only those, in the migrations table', function (): void {
    $ran = DB::connection(LandlordMigrations::CONNECTION)
        ->table('migrations')
        ->orderBy('migration')
        ->pluck('migration')
        ->all();

    $files = array_map(
        static fn (string $path): string => basename($path, '.php'),
        (array) glob(database_path(LandlordMigrations::PATH.'/*.php')),
    );

    sort($files);

    expect($ran)->toBe($files);
});

it('builds the failed_jobs table with the columns the queue needs', function (): void {
    $schema = Schema::connection(LandlordMigrations::CONNECTION);

    foreach (['id', 'uuid', 'connection', 'queue', 'payload', 'exception', 'failed_at'] as $column) {
        expect($schema->hasColumn('failed_jobs', $column))->toBeTrue();
    }
});

it('is idempotent: a second run applies nothing and still succeeds', function (): void {
    $before = DB::connection(LandlordMigrations::CONNECTION)->table('migrations')->count();

    expect(Artisan::call('ots:migrate-landlord', ['--force' => true]))->toBe(0)
        ->and(DB::connection(LandlordMigrations::CONNECTION)->table('migrations')->count())->toBe($before);
});

it('reports every landlord migration as ran in the status command', function (): void {
    $exitCode = Artisan::call('ots:migrate-landlord-status');

    // Artisan::output() drains the buffer, so it is read once per call.
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('Ran')
        ->and($output)->not->toContain('Pending');
});

it('rolls back in the testing environment', function (): void {
    expect(Artisan::call('ots:migrate-landlord-rollback'))->toBe(0)
        ->and(Schema::connection(LandlordMigrations::CONNECTION)->hasTable('failed_jobs'))->toBeFalse();
});

it('pretends with the landlord migrations, and only those', function (): void {
    // A pretend run reports what it would do, so the schema has to be empty for
    // the report to name anything. Rolling back first is what makes this test
    // independent of whatever ran before it.
    expect(Artisan::call('ots:migrate-landlord-rollback'))->toBe(0);

    $exitCode = Artisan::call('ots:migrate-landlord', ['--force' => true, '--pretend' => true]);
    $output = Artisan::output();

    $migrations = array_map(
        static fn (string $path): string => basename($path, '.php'),
        (array) glob(database_path(LandlordMigrations::PATH.'/*.php')),
    );

    expect($exitCode)->toBe(0)
        ->and($migrations)->not->toBeEmpty();

    foreach ($migrations as $migration) {
        expect($output)->toContain($migration);
    }

    // Pretending must not have touched the schema.
    expect(Schema::connection(LandlordMigrations::CONNECTION)->hasTable('failed_jobs'))->toBeFalse();
});

it('leaves the default connection untouched after a migration run', function (): void {
    // LandlordMigrations::using() pins the connection through
    // Migrator::usingConnection(), which restores it afterwards. If it did not,
    // every test after a migration run would quietly use another connection.
    expect(Artisan::call('ots:migrate-landlord', ['--force' => true]))->toBe(0)
        ->and(DB::getDefaultConnection())->toBe(LandlordMigrations::CONNECTION);
});
