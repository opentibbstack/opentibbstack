<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Tests\Support\LandlordSchemaState;
use Tests\Support\OpenLandlordTransaction;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * The test harness's own schema machinery (task P2-T0c).
 *
 * The landlord schema is built once per process and the rows are cleaned per
 * test, which is most of the suite's wall time. The three paths that decide
 * whether a rebuild happens are therefore worth as much as the code they speed
 * up, and each one is proved here against a real MySQL rather than reasoned
 * about: the warm no-op does nothing at all, a stale schema is rebuilt, and
 * OTS_TEST_REBUILD_LANDLORD forces a rebuild over a schema that looks current.
 * The dirty flag is proved too, because the row check cannot see what it is for.
 *
 * This file keeps the full refresh. Every test here deliberately damages the
 * schema or the process state, so each one has to start from a rebuilt schema,
 * and each one leaves a valid schema behind: the last thing every test does is
 * a rebuild, either its own or the next test's.
 *
 * The sentinel is an identity row under a reserved example domain, which can
 * never route anywhere, written with the query builder so no model, event or
 * audit write is involved.
 */

uses(RefreshesLandlordDatabase::class);

const T0C_SENTINEL = 'sentinel@example.invalid';

function t0cWriteSentinel(): void
{
    DB::connection(LandlordMigrations::CONNECTION)->table(Identity::TABLE)->insert([
        'email' => T0C_SENTINEL,
        'password' => null,
        // NOT NULL with no default since task T2, so the sentinel has to name a
        // type. Which one is irrelevant here: the row exists to be looked for.
        'account_type' => AccountType::PracticeUser->value,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function t0cSentinelSurvives(): bool
{
    return DB::connection(LandlordMigrations::CONNECTION)
        ->table(Identity::TABLE)
        ->where('email', T0C_SENTINEL)
        ->exists();
}

function t0cRanMigrations(): array
{
    return DB::connection(LandlordMigrations::CONNECTION)
        ->table('migrations')
        ->orderBy('migration')
        ->pluck('migration')
        ->all();
}

it('does nothing at all when the schema is already verified in this process', function (): void {
    // setUp has just rebuilt, so the state is verified and clean. The warm path
    // has to cost zero queries, not one cheap one: it runs before all 300-odd
    // tests that clean up per test instead of rebuilding.
    $connection = DB::connection(LandlordMigrations::CONNECTION);

    t0cWriteSentinel();

    $connection->flushQueryLog();
    $connection->enableQueryLog();

    $this->ensureLandlordSchema();

    $queries = $connection->getQueryLog();
    $connection->disableQueryLog();

    expect($queries)->toBe([])
        ->and(t0cSentinelSurvives())->toBeTrue();
});

it('rebuilds when a migration is recorded that the schema no longer has', function (): void {
    // The shape of "a migration was added since the last run", seen from the
    // other side: the recorded set and the file set disagree. Reached by
    // deleting a row rather than by adding a file, because a test may not write
    // a migration into the application's migration folder.
    LandlordSchemaState::forget();

    t0cWriteSentinel();

    DB::connection(LandlordMigrations::CONNECTION)
        ->table('migrations')
        ->where('migration', '2026_12_02_000000_create_failed_jobs_table')
        ->delete();

    expect(t0cRanMigrations())->not->toContain('2026_12_02_000000_create_failed_jobs_table');

    $this->ensureLandlordSchema();

    expect(t0cSentinelSurvives())->toBeFalse()
        ->and(t0cRanMigrations())->toBe($this->landlordMigrationFiles())
        ->and(Schema::connection(LandlordMigrations::CONNECTION)->hasTable('failed_jobs'))->toBeTrue();
});

it('rebuilds at the first landlord contact of a process, whatever the rows say', function (): void {
    // The hole the row check cannot see (task P2-T4). The `migrations` rows say
    // the schema is current; they say nothing about the rows in it. A previous
    // run that ended on a test which committed a tenant and its audit entry
    // leaves both in ots_testing, and a process that trusted the rows would hand
    // its first test the previous run's data — which is what
    // AuditEntryAppendOnlyTest and AuditLogTest, both of which count rows
    // absolutely and both of which run first, failed on.
    //
    // forget() is this process pretending it has just started. The rows are
    // left in perfect agreement on purpose, and the dirty flag is clear, so the
    // only thing that can cause a rebuild here is the first-contact rule.
    LandlordSchemaState::forget();

    t0cWriteSentinel();

    expect(t0cRanMigrations())->toBe($this->landlordMigrationFiles())
        ->and(LandlordSchemaState::isDirty())->toBeFalse()
        ->and(LandlordSchemaState::hasRebuilt())->toBeFalse();

    $this->ensureLandlordSchema();

    expect(t0cSentinelSurvives())->toBeFalse()
        ->and(LandlordSchemaState::hasRebuilt())->toBeTrue()
        ->and(t0cRanMigrations())->toBe($this->landlordMigrationFiles());
});

it('rebuilds once per process and not once per test', function (): void {
    // The cost of the rule above is one rebuild per run, not one per test: the
    // second contact is the warm no-op again, which has to cost zero queries
    // because the 300-odd tests on this path run through it.
    $connection = DB::connection(LandlordMigrations::CONNECTION);

    LandlordSchemaState::forget();

    $this->ensureLandlordSchema();

    t0cWriteSentinel();

    $connection->flushQueryLog();
    $connection->enableQueryLog();

    $this->ensureLandlordSchema();

    $queries = $connection->getQueryLog();
    $connection->disableQueryLog();

    expect($queries)->toBe([])
        ->and(t0cSentinelSurvives())->toBeTrue();
});

it('rebuilds when the process was marked dirty, without reading the rows', function (): void {
    // What the row check cannot see: a full-refresh test that drops a table and
    // deletes its migrations row leaves the rows and the files in agreement
    // over a schema that is missing a table. The rows here are left in perfect
    // agreement on purpose, so only the dirty flag can cause the rebuild.
    LandlordSchemaState::markDirty();

    t0cWriteSentinel();

    expect(t0cRanMigrations())->toBe($this->landlordMigrationFiles());

    $this->ensureLandlordSchema();

    expect(t0cSentinelSurvives())->toBeFalse()
        ->and(LandlordSchemaState::isDirty())->toBeFalse();
});

it('rebuilds when OTS_TEST_REBUILD_LANDLORD asks for it', function (): void {
    // The switch for a migration that is still being worked on, where the file
    // name has not changed but its contents have. Set with putenv() and read
    // with getenv(), so phpunit.xml holds no default for it.
    LandlordSchemaState::forget();

    t0cWriteSentinel();

    expect(t0cRanMigrations())->toBe($this->landlordMigrationFiles());

    putenv('OTS_TEST_REBUILD_LANDLORD=1');

    try {
        expect($this->landlordRebuildWasForced())->toBeTrue();

        $this->ensureLandlordSchema();
    } finally {
        putenv('OTS_TEST_REBUILD_LANDLORD');
    }

    expect(t0cSentinelSurvives())->toBeFalse()
        ->and($this->landlordRebuildWasForced())->toBeFalse();
});

it('sees a transaction disappear under a DDL statement and under a purge', function (): void {
    // The check Tests\Support\RollsBackLandlordRows fails a test on. Proved
    // against MySQL rather than assumed, because the client-side signal alone
    // is wrong: after the CREATE TABLE below, Connection::transactionLevel()
    // still reports 1 and only PDO::inTransaction() knows the transaction was
    // committed. The throwaway table is created and dropped inside this test,
    // so the schema this file rebuilds is the schema it leaves.
    $connection = DB::connection(LandlordMigrations::CONNECTION);

    $connection->beginTransaction();

    try {
        $pdoId = spl_object_id($connection->getPdo());

        expect(OpenLandlordTransaction::isStillOpen($connection, $pdoId))->toBeTrue()
            ->and(OpenLandlordTransaction::isStillOpen($connection, null))->toBeFalse();

        Schema::connection(LandlordMigrations::CONNECTION)->create('t0c_probe', static function (Blueprint $table): void {
            $table->id();
        });

        expect(OpenLandlordTransaction::isStillOpen($connection, $pdoId))->toBeFalse()
            ->and($connection->transactionLevel())->toBe(1);

        Schema::connection(LandlordMigrations::CONNECTION)->drop('t0c_probe');
    } finally {
        $connection->rollBack();
    }

    $connection->beginTransaction();

    $pdoId = spl_object_id($connection->getPdo());

    DB::purge(LandlordMigrations::CONNECTION);

    expect(OpenLandlordTransaction::isStillOpen(DB::connection(LandlordMigrations::CONNECTION), $pdoId))->toBeFalse();
});
