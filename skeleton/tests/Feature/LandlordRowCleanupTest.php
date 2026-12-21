<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Identity;
use OpenTibbStack\Core\Models\Landlord\IdentityTenant;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use Tests\Support\CleansLandlordRows;
use Tests\Support\CreatesTenantsForReal;

/*
 * The row cleanup the real-tenant files are isolated by (task P2-T0d).
 *
 * Tests\Support\CleansLandlordRows replaced a drop-every-table and a migration
 * run with four DELETEs for every test that provisions a tenant, which is 219
 * tests and was 136 seconds of a 371-second run. The cleanup is therefore worth
 * as much as the time it saves, and each of its promises is proved here against
 * a real MySQL rather than reasoned about.
 *
 * The cases run in file order and some of them are pairs: one test writes, the
 * next proves what the harness did between them. That is the only way to observe
 * a setUp and a tearDown from inside a test.
 *
 * Every row written here is a fixture under a reserved example domain or a
 * throwaway tenant name. No personal or clinical data, ever, not even made up
 * (AGENTS.md rule 11).
 */

uses(CleansLandlordRows::class, CreatesTenantsForReal::class);

const T0D_EMAIL = 'row-cleanup@example.invalid';

function t0dLandlord(): Connection
{
    return DB::connection(LandlordMigrations::CONNECTION);
}

/**
 * One row in each of the four tables the trait cleans, children last so the
 * foreign keys are satisfiable.
 *
 * @return array{identity: int, tenant: int}
 */
function t0dWriteRows(): array
{
    $identityId = (int) t0dLandlord()->table(Identity::TABLE)->insertGetId([
        'email' => T0D_EMAIL,
        'account_type' => AccountType::PracticeUser->value,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $tenantId = (int) t0dLandlord()->table('tenants')->insertGetId([
        'name' => 'Row Cleanup Practice',
        'subdomain' => 'rowcleanup',
        'database' => 'ots_tenant_rowcleanup',
        'db_username' => 'ots_t_rowcleanup',
        'db_password' => str_repeat('a', 32),
        'state' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    t0dLandlord()->table(IdentityTenant::TABLE)->insert([
        'identity_id' => $identityId,
        'tenant_id' => $tenantId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    t0dLandlord()->table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(),
        'connection' => 'redis',
        'queue' => 'ots_t_rowcleanup',
        'payload' => '{}',
        'exception' => 'Fixture, task P2-T0d.',
        'failed_at' => now(),
    ]);

    return ['identity' => $identityId, 'tenant' => $tenantId];
}

/**
 * How many rows each cleaned table holds.
 *
 * @return array<string, int>
 */
function t0dRowCounts(): array
{
    $counts = [];

    foreach ([IdentityTenant::TABLE, Identity::TABLE, 'tenants', 'failed_jobs'] as $table) {
        $counts[$table] = t0dLandlord()->table($table)->count();
    }

    return $counts;
}

it('starts a test with every table it cleans empty', function (): void {
    expect(t0dRowCounts())->toBe([
        IdentityTenant::TABLE => 0,
        Identity::TABLE => 0,
        'tenants' => 0,
        'failed_jobs' => 0,
    ]);
});

it('deletes a row in each of the four tables when the test ends', function (): void {
    // The whole promise of the trait, driven by calling the tearDown hook itself:
    // the rows are committed — no transaction and no rebuild is involved — and
    // they are gone afterwards.
    t0dWriteRows();

    expect(t0dRowCounts())->toBe([
        IdentityTenant::TABLE => 1,
        Identity::TABLE => 1,
        'tenants' => 1,
        'failed_jobs' => 1,
    ]);

    $this->tearDownCleansLandlordRows();

    expect(t0dRowCounts())->toBe([
        IdentityTenant::TABLE => 0,
        Identity::TABLE => 0,
        'tenants' => 0,
        'failed_jobs' => 0,
    ])
        ->and(t0dLandlord()->table(Identity::TABLE)->where('email', T0D_EMAIL)->exists())->toBeFalse();
});

it('writes a row the next test must not count', function (): void {
    // Half of a deliberate pair with the case below: this one leaves four
    // committed rows behind and cleans up nothing itself.
    t0dWriteRows();

    expect(t0dRowCounts()['tenants'])->toBe(1);
});

it('counts none of a previous test\'s rows', function (): void {
    // The other half, and what a Group B file depends on: whatever the file
    // before it committed, a test starts from empty tables. Under
    // --order-by=random this case may run before its pair, where it still holds
    // and proves less; in file order it is the end-to-end proof.
    expect(t0dRowCounts())->toBe([
        IdentityTenant::TABLE => 0,
        Identity::TABLE => 0,
        'tenants' => 0,
        'failed_jobs' => 0,
    ])
        ->and(t0dLandlord()->table(Identity::TABLE)->where('email', T0D_EMAIL)->exists())->toBeFalse();
});

it('cleans in setUp as well, which is the net under a test that threw', function (): void {
    // A test killed before its own afterEach leaves committed rows behind, and
    // the next test's setUp is what covers that. Driven here by calling the setUp
    // hook itself: it is the same method Laravel calls, and the rows it finds are
    // in the same state a crashed test would have left them in.
    t0dWriteRows();

    expect(t0dRowCounts()[Identity::TABLE])->toBe(1);

    $this->setUpCleansLandlordRows();

    expect(t0dRowCounts())->toBe([
        IdentityTenant::TABLE => 0,
        Identity::TABLE => 0,
        'tenants' => 0,
        'failed_jobs' => 0,
    ]);
});

it('never deletes an audit entry', function (): void {
    // AGENTS.md rule 20: the audit log is append-only and the test harness is no
    // exception to that. Written with the query builder, which is the one verb
    // the statement policy permits on a protected table.
    $before = (int) t0dLandlord()->table(AuditEntry::TABLE)->max('id');

    t0dLandlord()->table(AuditEntry::TABLE)->insert([
        'occurred_at' => now(),
        'action' => 'test.row_cleanup_probe',
        'actor_type' => 'system',
        'actor_label' => 'task P2-T0d',
        'subject_type' => 'test',
        'subject_id' => 'p2-t0d',
        'context' => '[]',
    ]);

    $this->cleanLandlordRows();

    expect(t0dLandlord()->table(AuditEntry::TABLE)->where('id', '>', $before)->count())->toBe(1);
});

it('never deletes a migrations row', function (): void {
    // Deleting one would send the once-per-process check back to a full rebuild,
    // which is the cost this trait exists to avoid.
    $before = t0dLandlord()->table('migrations')->count();

    expect($before)->toBeGreaterThan(0);

    $this->cleanLandlordRows();

    expect(t0dLandlord()->table('migrations')->count())->toBe($before);
});

it('leaves a test counting only its own audit entries', function (): void {
    // The entry written two cases above is still in the table, because nothing
    // deletes one. What a test's own baseline promises is that the entries after
    // it are the ones the code under test wrote, and here nothing has.
    expect(t0dLandlord()->table(AuditEntry::TABLE)->count())->toBeGreaterThan(0)
        ->and(t0dLandlord()->table(AuditEntry::TABLE)->where('id', '>', $this->landlordAuditBaseline)->count())
        ->toBe(0);
});

it('refuses to delete a row from a database that is not a test database', function (): void {
    // The guard RefreshesLandlordDatabase states for the schema, stated for the
    // rows as well (task P2-T0d). The name below is never connected to: the guard
    // reads the configured name and throws before any statement, which is the
    // point of checking it here rather than trusting the caller.
    $connection = 'database.connections.'.LandlordMigrations::CONNECTION.'.database';
    $original = (string) config($connection);

    config([$connection => 'ots_landlord']);
    DB::purge(LandlordMigrations::CONNECTION);

    try {
        expect(fn () => $this->cleanLandlordRows())
            ->toThrow(RuntimeException::class, 'does not end in _testing');
    } finally {
        config([$connection => $original]);
        DB::purge(LandlordMigrations::CONNECTION);
    }
});

it('drops a tenant database before it deletes the row that named it', function (): void {
    // The order that matters, and the one thing a mistake here would cost: the
    // teardown works out which databases to drop from the `tenants` rows, so a
    // row deleted first would leave an ots_t_<id>_testing database on the server
    // with nothing naming it.
    //
    // Driven inside one test rather than across a pair of them, by calling the
    // two steps in the order the lifecycle calls them: Tests\TestCase::tearDown()
    // drops the databases before parent::tearDown() runs this trait's hook. A
    // pair would prove the same thing in file order and nothing at all under
    // --order-by=random.
    $this->prepareRealTenantCreation();

    $tenant = app(CreateTenant::class)->create('Order Practice', 'rowcleanuporder');

    $database = (string) $tenant->getAttribute('database');

    expect($this->databaseExists($database))->toBeTrue()
        ->and(t0dRowCounts()['tenants'])->toBe(1);

    // Step one, as Tests\TestCase::tearDown() runs it: the row is still there to
    // be read, so the database behind it can be found and dropped.
    $this->cleanUpRealTenants();

    expect($this->databaseExists($database))->toBeFalse()
        ->and(t0dRowCounts()['tenants'])->toBe(1);

    // Step two, as parent::tearDown() runs it: the row goes once nothing needs
    // it any more.
    $this->tearDownCleansLandlordRows();

    expect(t0dRowCounts()['tenants'])->toBe(0);
});
