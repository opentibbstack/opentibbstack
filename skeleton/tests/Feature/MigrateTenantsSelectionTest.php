<?php

declare(strict_types=1);

use Illuminate\Console\OutputStyle;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Artisan;
use OpenTibbStack\Core\Console\MigrateTenantsCommand;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Exceptions\TenantDatabaseUnusable;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantMigrations;
use OpenTibbStack\Core\Tenancy\TenantWriteGate;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * Which tenants ots:migrate-tenants selects, and what it leaves current
 * (Phase 1 task T3a).
 *
 * **No tenant database is created by this file.** Everything here is about
 * selection, ordering, the state default, failure handling and the audit
 * entries, and none of that needs a schema: the tenant rows are written by
 * hand onto the landlord connection and the migration step is a spy that
 * records what it was asked to do. `tests/Feature/MigrateTenantsTest.php` and
 * `tests/Feature/Isolation/MigrateTenantsIsolationTest.php` are where real
 * tenants, real databases and a real migration are needed, and each real
 * tenant leaves an empty database behind that nothing can drop.
 *
 * The rows carry database and account names that look right and exist nowhere.
 * They end in `_absent`, not `_testing`, so no cleanup helper in the suite
 * recognises them as a throwaway tenant it should touch.
 *
 * The spy is an internal, unsealed class resolved from the container, replaced
 * whole, exactly as the T6 failure tests replace a creation step. There is no
 * test-only branch in the command or in TenantMigrations.
 */

uses(RefreshesLandlordDatabase::class);

/**
 * A migration step that records every call and never touches MySQL.
 */
final class T3aSpyTenantMigrations extends TenantMigrations
{
    /**
     * The tenant ids `assertReachable()` was called for, in order.
     *
     * @var list<int>
     */
    public array $reached = [];

    /**
     * The tenant ids `runFor()` was called for, in order.
     *
     * @var list<int>
     */
    public array $ran = [];

    /**
     * Whether a tenant was already current when `assertReachable()` was
     * entered, per call, in order.
     *
     * This is the between-iterations check: the command forgets its tenant
     * after every iteration, so every entry here has to be false — including
     * the second and the third, which is what a loop that leaked a tenant
     * would get wrong.
     *
     * @var list<bool>
     */
    public array $currentAtEntry = [];

    /**
     * The migrator options the command passed, per `runFor()` call.
     *
     * @var list<array<string, mixed>>
     */
    public array $options = [];

    /**
     * Tenant ids that cannot be reached. Reported as `unreachable`.
     *
     * @var list<int>
     */
    public array $unreachable = [];

    /**
     * Tenant ids whose migration throws. Reported as `failed`.
     *
     * @var list<int>
     */
    public array $failing = [];

    /**
     * What `runFor()` reports as having run, for a tenant that is neither
     * unreachable nor failing.
     *
     * @var list<string>
     */
    public array $reports = ['2026_12_07_000000_create_t3a_probe_table'];

    public function assertReachable(Tenant $tenant): void
    {
        $this->currentAtEntry[] = Tenant::checkCurrent();
        $this->reached[] = $tenant->id;

        if (in_array($tenant->id, $this->unreachable, true)) {
            throw TenantDatabaseUnusable::missingValue('database', $tenant->id);
        }
    }

    public function runFor(Tenant $tenant, ?OutputStyle $output = null, array $options = []): array
    {
        $this->ran[] = $tenant->id;
        $this->options[] = $options;

        if (in_array($tenant->id, $this->failing, true)) {
            throw new RuntimeException('a tenant migration failed');
        }

        return $this->reports;
    }
}

/**
 * Install the spy and hand it back.
 */
function t3aSpy(): T3aSpyTenantMigrations
{
    $spy = new T3aSpyTenantMigrations(app(Migrator::class), app(), app(TenantWriteGate::class));

    app()->instance(TenantMigrations::class, $spy);

    return $spy;
}

/**
 * Write one tenant row by hand, with no database behind it.
 */
function t3aTenant(int $id, string $subdomain, TenantState $state): Tenant
{
    $tenant = new Tenant;

    $tenant->forceFill([
        'id' => $id,
        // tenants.name is encrypted data (decision 0015). A made-up practice
        // name, written and never read back.
        'name' => 'Selection Practice '.$id,
        'subdomain' => $subdomain,
        'database' => 'ots_t_'.$id.'_absent',
        'db_username' => 'ots_t_'.$id.'_absent',
        'db_password' => str_repeat('a', 32),
        'state' => $state,
    ]);

    $tenant->save();

    return $tenant;
}

/**
 * The four states, one tenant each, ids ascending in state order.
 *
 * @return array<string, Tenant>
 */
function t3aTenantOfEveryState(): array
{
    return [
        'active' => t3aTenant(4_100_001, 'sel-active', TenantState::Active),
        'read-only' => t3aTenant(4_100_002, 'sel-read-only', TenantState::ReadOnly),
        'suspended' => t3aTenant(4_100_003, 'sel-suspended', TenantState::Suspended),
        'exited' => t3aTenant(4_100_004, 'sel-exited', TenantState::Exited),
    ];
}

/**
 * The audit entries this test wrote, in order.
 *
 * @return list<AuditEntry>
 */
function t3aAuditEntries(int $baseline): array
{
    return AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();
}

afterEach(function (): void {
    Tenant::forgetCurrent();
});

it('migrates active and read-only tenants by default', function (): void {
    $tenants = t3aTenantOfEveryState();
    $spy = t3aSpy();

    $exitCode = Artisan::call('ots:migrate-tenants', ['--force' => true]);

    expect($exitCode)->toBe(0)
        ->and($spy->ran)->toBe([$tenants['active']->id, $tenants['read-only']->id]);
});

it('migrates suspended tenants only when they are asked for', function (): void {
    $tenants = t3aTenantOfEveryState();
    $spy = t3aSpy();

    $exitCode = Artisan::call('ots:migrate-tenants', ['--force' => true, '--state' => ['suspended']]);

    expect($exitCode)->toBe(0)
        ->and($spy->ran)->toBe([$tenants['suspended']->id]);
});

it('migrates exited tenants only when they are asked for', function (): void {
    $tenants = t3aTenantOfEveryState();
    $spy = t3aSpy();

    $exitCode = Artisan::call('ots:migrate-tenants', ['--force' => true, '--state' => ['exited']]);

    expect($exitCode)->toBe(0)
        ->and($spy->ran)->toBe([$tenants['exited']->id]);
});

it('refuses a state that does not exist, and migrates nothing', function (): void {
    t3aTenantOfEveryState();
    $spy = t3aSpy();

    $exitCode = Artisan::call('ots:migrate-tenants', ['--force' => true, '--state' => ['offline']]);

    expect($exitCode)->toBe(1)
        ->and($spy->ran)->toBe([])
        ->and(Artisan::output())->toContain('offline')
        // The message lists the four real states, so an operator does not have
        // to go and find them.
        ->toContain('read-only');
});

it('selects one tenant by subdomain, whatever its state', function (): void {
    $tenants = t3aTenantOfEveryState();
    $spy = t3aSpy();

    $exitCode = Artisan::call('ots:migrate-tenants', ['--force' => true, '--tenant' => ['sel-suspended']]);

    expect($exitCode)->toBe(0)
        ->and($spy->ran)->toBe([$tenants['suspended']->id]);
});

it('selects one tenant by id, whatever its state', function (): void {
    $tenants = t3aTenantOfEveryState();
    $spy = t3aSpy();

    $exitCode = Artisan::call('ots:migrate-tenants', [
        '--force' => true,
        '--tenant' => [(string) $tenants['exited']->id],
    ]);

    expect($exitCode)->toBe(0)
        ->and($spy->ran)->toBe([$tenants['exited']->id]);
});

it('selects several named tenants at once, in id order, without repeating one', function (): void {
    $tenants = t3aTenantOfEveryState();
    $spy = t3aSpy();

    $exitCode = Artisan::call('ots:migrate-tenants', [
        '--force' => true,
        '--tenant' => ['sel-read-only', (string) $tenants['active']->id, 'sel-read-only'],
    ]);

    expect($exitCode)->toBe(0)
        ->and($spy->ran)->toBe([$tenants['active']->id, $tenants['read-only']->id]);
});

it('refuses a named tenant that matches nothing, and migrates nothing', function (): void {
    t3aTenantOfEveryState();
    $spy = t3aSpy();

    $exitCode = Artisan::call('ots:migrate-tenants', ['--force' => true, '--tenant' => ['sel-absent']]);

    expect($exitCode)->toBe(1)
        ->and($spy->ran)->toBe([])
        ->and(Artisan::output())->toContain('sel-absent');
});

it('never names a tenant by its practice name in its output', function (): void {
    $tenants = t3aTenantOfEveryState();
    t3aSpy();

    Artisan::call('ots:migrate-tenants', ['--force' => true]);

    $output = Artisan::output();

    // Decision 0015: a tenant is identified by id or subdomain in anything a
    // human or a log file reads.
    expect($output)->not->toContain($tenants['active']->name)
        ->and($output)->toContain('sel-active');
});

it('leaves no tenant current between iterations or after the run', function (): void {
    t3aTenantOfEveryState();
    $spy = t3aSpy();

    $exitCode = Artisan::call('ots:migrate-tenants', [
        '--force' => true,
        '--state' => ['active', 'read-only', 'suspended', 'exited'],
    ]);

    expect($exitCode)->toBe(0)
        ->and($spy->currentAtEntry)->toHaveCount(4)
        ->and($spy->currentAtEntry)->toBe([false, false, false, false])
        ->and(Tenant::checkCurrent())->toBeFalse();
});

it('leaves no tenant current after a tenant fails, and migrates the rest', function (): void {
    $tenants = t3aTenantOfEveryState();
    $spy = t3aSpy();
    $spy->failing = [$tenants['active']->id];

    $exitCode = Artisan::call('ots:migrate-tenants', ['--force' => true]);

    expect($exitCode)->toBe(1)
        ->and($spy->ran)->toBe([$tenants['active']->id, $tenants['read-only']->id])
        ->and($spy->currentAtEntry)->toBe([false, false])
        ->and(Tenant::checkCurrent())->toBeFalse();
});

it('stops at the first failure when it is told to', function (): void {
    $tenants = t3aTenantOfEveryState();
    $spy = t3aSpy();
    $spy->failing = [$tenants['active']->id];

    $exitCode = Artisan::call('ots:migrate-tenants', ['--force' => true, '--stop-on-failure' => true]);

    expect($exitCode)->toBe(1)
        ->and($spy->ran)->toBe([$tenants['active']->id])
        ->and(Tenant::checkCurrent())->toBeFalse();
});

it('reports a tenant it cannot reach as unreachable, without repairing it', function (): void {
    $tenants = t3aTenantOfEveryState();
    $spy = t3aSpy();
    $spy->unreachable = [$tenants['active']->id];

    $exitCode = Artisan::call('ots:migrate-tenants', ['--force' => true]);

    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        // The probe refused, so the migration step was never entered for that
        // tenant: unreachable and failed are different outcomes.
        ->and($spy->reached)->toBe([$tenants['active']->id, $tenants['read-only']->id])
        ->and($spy->ran)->toBe([$tenants['read-only']->id])
        ->and($output)->toContain(MigrateTenantsCommand::OUTCOME_UNREACHABLE)
        ->and($output)->toContain('Nothing was created, dropped or repaired.');
});

it('passes --pretend and --step through to the migrator and audits neither', function (): void {
    t3aTenantOfEveryState();
    $spy = t3aSpy();
    $baseline = $this->landlordAuditBaseline;

    $exitCode = Artisan::call('ots:migrate-tenants', [
        '--force' => true,
        '--pretend' => true,
        '--step' => true,
    ]);

    expect($exitCode)->toBe(0)
        ->and($spy->options)->toHaveCount(2)
        ->and($spy->options[0])->toBe(['pretend' => true, 'step' => true])
        ->and(Artisan::output())->toContain(MigrateTenantsCommand::OUTCOME_PRETENDED)
        // A pretended run changed nothing, so there is nothing to record.
        ->and(t3aAuditEntries($baseline))->toBe([]);
});

it('audits one entry per tenant that changed, and none for a tenant with nothing pending', function (): void {
    $tenants = t3aTenantOfEveryState();
    $spy = t3aSpy();
    $baseline = $this->landlordAuditBaseline;

    Artisan::call('ots:migrate-tenants', ['--force' => true, '--tenant' => ['sel-active']]);

    $entries = t3aAuditEntries($baseline);

    expect($entries)->toHaveCount(1);

    $entry = $entries[0];

    expect($entry->action)->toBe(MigrateTenantsCommand::AUDIT_ACTION_MIGRATED)
        ->and($entry->subject_type)->toBe(MigrateTenantsCommand::AUDIT_SUBJECT)
        ->and($entry->subject_id)->toBe((string) $tenants['active']->id)
        ->and($entry->tenant_id)->toBe($tenants['active']->id)
        ->and($entry->context)->toBe(['migrations' => 1, 'step' => false]);

    // Nothing pending for the second run: no second entry.
    $spy->reports = [];

    Artisan::call('ots:migrate-tenants', ['--force' => true, '--tenant' => ['sel-active']]);

    expect(t3aAuditEntries($baseline))->toHaveCount(1)
        ->and(Artisan::output())->toContain(MigrateTenantsCommand::OUTCOME_UP_TO_DATE);
});

it('audits a failure with the step it stopped at, and nothing else', function (): void {
    $tenants = t3aTenantOfEveryState();
    $spy = t3aSpy();
    $spy->unreachable = [$tenants['active']->id];
    $spy->failing = [$tenants['read-only']->id];
    $baseline = $this->landlordAuditBaseline;

    Artisan::call('ots:migrate-tenants', ['--force' => true]);

    $entries = t3aAuditEntries($baseline);

    expect($entries)->toHaveCount(2)
        ->and($entries[0]->action)->toBe(MigrateTenantsCommand::AUDIT_ACTION_FAILED)
        ->and($entries[0]->tenant_id)->toBe($tenants['active']->id)
        ->and($entries[0]->context)->toBe(['failed_at' => MigrateTenantsCommand::FAILED_AT_CONNECTION])
        ->and($entries[1]->action)->toBe(MigrateTenantsCommand::AUDIT_ACTION_FAILED)
        ->and($entries[1]->tenant_id)->toBe($tenants['read-only']->id)
        ->and($entries[1]->context)->toBe(['failed_at' => MigrateTenantsCommand::FAILED_AT_MIGRATION]);
});

it('says so and migrates nothing when no tenant matches the states', function (): void {
    $spy = t3aSpy();

    $exitCode = Artisan::call('ots:migrate-tenants', ['--force' => true]);

    expect($exitCode)->toBe(0)
        ->and($spy->ran)->toBe([])
        ->and(Artisan::output())->toContain('No tenant matched');
});
