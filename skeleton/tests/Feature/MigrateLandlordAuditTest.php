<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Audit\ActingIdentity;
use OpenTibbStack\Core\Audit\ActorResolver;
use OpenTibbStack\Core\Audit\AuditLog;
use OpenTibbStack\Core\Audit\OsUser;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Console\MigrateLandlordCommand;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * ots:migrate-landlord records what it did (AGENTS.md rule 18, task T-A2).
 *
 * The test harness has already migrated the landlord schema by the time a test
 * runs, so "a run that changes something" is arranged by taking one migration
 * back off the repository and dropping the table it made. `failed_jobs` is used
 * for that because it is not a protected table: dropping the audit table itself
 * would need a statement-policy bypass, and only two files in the repository may
 * hold one.
 */

uses(RefreshesLandlordDatabase::class);

const FAILED_JOBS_MIGRATION = '2026_12_02_000000_create_failed_jobs_table';

/**
 * The entries written since the test began.
 *
 * The harness rebuilds the schema by running the command under test, so there
 * is always one entry in the table before a test starts, recording that run,
 * and no way to remove it: the audit log is append-only. Everything below
 * counts and reads from after that baseline.
 *
 * @return list<AuditEntry>
 */
function auditEntriesSince(int $baseline): array
{
    return AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();
}

/**
 * Make exactly one migration pending again.
 */
function makeOneMigrationPending(): void
{
    Schema::connection(LandlordMigrations::CONNECTION)->drop('failed_jobs');

    DB::connection(LandlordMigrations::CONNECTION)
        ->table('migrations')
        ->where('migration', FAILED_JOBS_MIGRATION)
        ->delete();
}

/**
 * Point the audit log at another table, to drive the two failure branches
 * against a real database.
 */
function auditLogAimedAt(string $table): void
{
    app()->instance(AuditLog::class, new AuditLog(
        // A console actor and no signed-in account: this file drives
        // `ots:migrate-landlord`, which runs at a terminal. The pinned identity
        // is empty and the signed-in lookup answers nobody, so the resolver
        // takes its console branch (task T14).
        new ActorResolver(
            OsUser::forThisMachine(),
            static fn (): bool => true,
            new ActingIdentity,
            static fn (): ?int => null,
        ),
        static fn (): ?string => null,
        static fn (): AuditEntry => (new AuditEntry)->setTable($table),
    ));
}

it('records a run that changed the schema', function (): void {
    makeOneMigrationPending();

    $exitCode = Artisan::call('ots:migrate-landlord', ['--force' => true]);

    $entries = auditEntriesSince($this->landlordAuditBaseline);

    expect($exitCode)->toBe(0)
        ->and($entries)->toHaveCount(1);

    $entry = $entries[0];

    expect($entry->action)->toBe(MigrateLandlordCommand::AUDIT_ACTION)
        ->and($entry->subject_type)->toBe('landlord-database')
        ->and($entry->subject_id)->toBeNull()
        ->and($entry->tenant_id)->toBeNull()
        ->and($entry->reason)->toBeNull()
        ->and($entry->context)->toBe(['migrations' => 1, 'step' => false])
        ->and(Schema::connection(LandlordMigrations::CONNECTION)->hasTable('failed_jobs'))->toBeTrue();
});

it('records the step option, because it changes how a rollback behaves', function (): void {
    makeOneMigrationPending();

    Artisan::call('ots:migrate-landlord', ['--force' => true, '--step' => true]);

    $entries = auditEntriesSince($this->landlordAuditBaseline);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->context)->toBe(['migrations' => 1, 'step' => true]);
});

it('records nothing for a run with nothing to do', function (): void {
    // An audit log filling up with entries saying "no change" is harder to read
    // for no gain, and decision 0007 already warns the table grows quickly.
    $exitCode = Artisan::call('ots:migrate-landlord', ['--force' => true]);

    expect($exitCode)->toBe(0)
        ->and(auditEntriesSince($this->landlordAuditBaseline))->toBe([]);
});

it('records nothing for a pretend run', function (): void {
    makeOneMigrationPending();

    $exitCode = Artisan::call('ots:migrate-landlord', ['--force' => true, '--pretend' => true]);

    expect($exitCode)->toBe(0)
        ->and(auditEntriesSince($this->landlordAuditBaseline))->toBe([])
        ->and(Schema::connection(LandlordMigrations::CONNECTION)->hasTable('failed_jobs'))->toBeFalse();
});

it('warns and succeeds when the audit table does not exist yet', function (): void {
    // The bootstrap case: an installation whose landlord migration folder has
    // no audit table in it. There is nowhere to write the entry, so the run
    // says so and succeeds — this is the one audit failure any command
    // tolerates, and only this one.
    makeOneMigrationPending();
    auditLogAimedAt('landlord_audit_not_here');

    $exitCode = Artisan::call('ots:migrate-landlord', ['--force' => true]);

    // Fetched once: Artisan::output() empties the buffer it returns.
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('was not audited')
        ->and($output)->toContain(AuditEntry::TABLE)
        ->and(Schema::connection(LandlordMigrations::CONNECTION)->hasTable('failed_jobs'))->toBeTrue();
});

it('exits non-zero when the audit write fails for any other reason', function (): void {
    // The schema changed and nothing recorded it. That is a failed run, even
    // though the migrations themselves worked.
    makeOneMigrationPending();
    auditLogAimedAt('migrations');

    $exitCode = Artisan::call('ots:migrate-landlord', ['--force' => true]);

    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('not recorded')
        ->and(Schema::connection(LandlordMigrations::CONNECTION)->hasTable('failed_jobs'))->toBeTrue();
});

it('keeps the statement and its bindings out of the failure message', function (): void {
    // A query exception carries the statement with its bindings interpolated,
    // and this statement's bindings are an audit entry (AGENTS.md rule 11).
    makeOneMigrationPending();
    auditLogAimedAt('migrations');

    Artisan::call('ots:migrate-landlord', ['--force' => true]);

    $output = Artisan::output();

    expect($output)->not->toContain('insert into')
        ->and($output)->not->toContain(OsUser::forThisMachine()->label());
});
