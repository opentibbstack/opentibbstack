<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use OpenTibbStack\Core\Console\TenantOrphansCommand;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\TenantDatabaseProvisioner;
use OpenTibbStack\Core\Database\TenantObjectInventory;
use OpenTibbStack\Core\Enums\TenantCreationStep;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use OpenTibbStack\Core\Tenancy\OrphanReport;
use OpenTibbStack\Core\Tenancy\TenantNames;
use Tests\Support\CreatesTenantsForReal;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * `ots:tenant-orphans` against real tenant databases and real MySQL accounts
 * (Phase 1 task T6a).
 *
 * Two tests, one tenant each, and both databases are dropped at teardown since
 * task T9b — including the first test's, whose tenant row it deletes on
 * purpose, because teardown drops the names the test process allocated rather
 * than the names still in the `tenants` table. Everything that does not need a
 * real database is in
 * `tests/Feature/TenantOrphansCommandTest.php` (no database at all) and
 * `tests/Unit/TenantOrphanReportTest.php` (no application at all).
 *
 * ## It never asserts a clean server
 *
 * The development server this runs against holds hundreds of empty tenant
 * schemas from earlier runs, and `CreatesTenantsForReal` draws its ids from a
 * random base, so ids are reused across refreshes. Every assertion is filtered
 * to the one tenant the test created — by id, by database name or by account
 * name — and the exit code is only asserted to be "found something". "Found
 * nothing" is proved in the unit test, where the inventory is a literal.
 *
 * ## What it cleans up
 *
 * `CreatesTenantsForReal` drops the tables and the account of every tenant
 * **still in the `tenants` table** after each test, and the databases this test
 * process allocated whether or not their rows survive. The first test here
 * deletes its row on purpose, so it drops that account itself before it
 * finishes; otherwise it would leave a live MySQL account behind on a
 * development machine, which is exactly the leftover this command exists to
 * report.
 */

uses(RefreshesLandlordDatabase::class, CreatesTenantsForReal::class);

beforeEach(function (): void {
    $this->prepareRealTenantCreation();
});

afterEach(function (): void {
    $this->cleanUpRealTenants();
});

/**
 * Prove the account axis is readable here, and fail loudly if it is not.
 *
 * `AGENTS.md` rule 27: no test skips itself. Without the grant these two tests
 * would pass while proving nothing about an account.
 */
function t6aRealRequireAccountGrant(): void
{
    try {
        app(TenantObjectInventory::class)->accounts(
            TenantObjectInventory::likeFor(TenantNames::PREFIX, app(TenantNames::class)->suffix),
        );
    } catch (QueryException) {
        test()->fail(sprintf(
            'This test proves a MySQL account finding, and the provisioning account cannot read mysql.user on '
            .'this server. Grant it [%s] — two non-secret columns, never a password hash. See '
            .'skeleton/README.md, "The provisioning credential".',
            TenantOrphansCommand::ACCOUNT_GRANT,
        ));
    }
}

/**
 * Run the command with `--json` and hand back the exit code and the report.
 *
 * @return array{0: int, 1: array<string, mixed>}
 */
function t6aRealRun(): array
{
    $exit = Artisan::call('ots:tenant-orphans', ['--json' => true]);

    /** @var array<string, mixed> $report */
    $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    return [$exit, $report];
}

/**
 * Every finding in a report matching one field value, as `finding => detail`.
 *
 * @param  array<string, mixed>  $report
 * @return array<string, string>
 */
function t6aRealFindingsWhere(array $report, string $field, int|string $value): array
{
    /** @var list<array<string, mixed>> $findings */
    $findings = $report['findings'] ?? [];

    $mine = [];

    foreach ($findings as $finding) {
        if (($finding[$field] ?? null) === $value) {
            $mine[(string) $finding['finding']] = (string) $finding['detail'];
        }
    }

    return $mine;
}

it('says nothing about a tenant it just created, and reports its database and account once the row is gone', function (): void {
    t6aRealRequireAccountGrant();

    $tenant = app(CreateTenant::class)->create('Orphan Check Practice', 'orphan-check-one');

    $id = (int) $tenant->getKey();
    $database = $tenant->database;
    $account = $tenant->db_username;

    [, $report] = t6aRealRun();

    // Filtered to this tenant on purpose: the rest of the report is whatever
    // earlier runs left on this server.
    expect(t6aRealFindingsWhere($report, 'tenant_id', $id))->toBe([]);

    $tenant->delete();

    [$exit, $afterDelete] = t6aRealRun();

    expect($exit)->toBe(TenantOrphansCommand::FAILURE)
        ->and(array_keys(t6aRealFindingsWhere($afterDelete, 'database', $database)))
        ->toBe([OrphanReport::DATABASE_WITHOUT_ROW])
        ->and(array_keys(t6aRealFindingsWhere($afterDelete, 'account', $account)))
        ->toBe([OrphanReport::ACCOUNT_WITHOUT_ROW]);

    // The row is gone, so the harness cannot find this account any more. Drop
    // it here rather than leaving a live credential on the machine.
    app(TenantDatabaseProvisioner::class)->dropAccount($account);
});

it('tells a failed activation from a deliberate suspension by the audit log, and reports an emptied database', function (): void {
    t6aRealRequireAccountGrant();

    $tenant = app(CreateTenant::class)->create('Orphan Check Suspended', 'orphan-check-two');

    $id = (int) $tenant->getKey();

    $tenant->forceFill(['state' => TenantState::Suspended]);
    $tenant->save();

    [$exit, $report] = t6aRealRun();

    expect($exit)->toBe(TenantOrphansCommand::FAILURE)
        ->and(t6aRealFindingsWhere($report, 'tenant_id', $id))
        ->toHaveKey(OrphanReport::SUSPENDED_COMPLETE)
        ->and(t6aRealFindingsWhere($report, 'tenant_id', $id)[OrphanReport::SUSPENDED_COMPLETE])
        ->toContain('audit: '.OrphanReport::EVIDENCE_NONE);

    // Now the central log says the creation stopped at the activation step,
    // which is the one thing that tells the two cases apart.
    app(WritesAudit::class)->write(
        action: CreateTenant::AUDIT_ACTION_FAILED,
        subjectType: CreateTenant::AUDIT_SUBJECT,
        subjectId: (string) $id,
        tenantId: $id,
        context: ['step' => TenantCreationStep::Activation->value],
    );

    [, $withEvidence] = t6aRealRun();

    expect(t6aRealFindingsWhere($withEvidence, 'tenant_id', $id)[OrphanReport::SUSPENDED_COMPLETE])
        ->toContain('audit: '.OrphanReport::EVIDENCE_ACTIVATION);

    // Emptying the database is what a rollback at the migrations step does, and
    // it turns a complete suspended tenant into the signature leftover.
    app(TenantDatabaseProvisioner::class)->dropAllTables($tenant->database);

    [, $emptied] = t6aRealRun();

    $findings = t6aRealFindingsWhere($emptied, 'tenant_id', $id);

    expect($findings)->toHaveKey(OrphanReport::EMPTY_DATABASE)
        ->and($findings)->toHaveKey(OrphanReport::SUSPENDED_INCOMPLETE)
        ->and($findings)->not->toHaveKey(OrphanReport::SUSPENDED_COMPLETE);
});
