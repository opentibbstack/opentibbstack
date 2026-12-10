<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use OpenTibbStack\Core\Console\MigrationLock;
use OpenTibbStack\Core\Console\SetTenantStateCommand;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Enums\TenantStateChangeRefusal;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\ChangeTenantState;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * ots:set-tenant-state, the platform-admin command that changes a tenant's
 * state (Phase 1 deliverable 8, task T11).
 *
 * **No tenant database is created by this file.** Everything here is about the
 * conversation, the transition rules, the refusals and the audit entries, and
 * none of that needs a schema: the tenant rows are written by hand onto the
 * landlord connection, and the moves covered here are the ones that need no
 * migration at all. `tests/Feature/TenantStateResumeTest.php` is where the
 * resume ordering, the migration failures and the lock are proved.
 *
 * The rows carry database and account names that look right and exist nowhere.
 * They end in `_absent`, not `_testing`, so no cleanup helper in the suite
 * recognises them as a throwaway tenant it should touch.
 */

uses(RefreshesLandlordDatabase::class);

afterEach(function (): void {
    Tenant::forgetCurrent();
});

/**
 * Write one tenant row by hand, with no database behind it.
 */
function t11Tenant(TenantState $state, string $subdomain = 'statehouse', ?int $id = null): Tenant
{
    $id ??= random_int(5_100_000, 5_999_999);

    $tenant = new Tenant;

    $tenant->forceFill([
        'id' => $id,
        // tenants.name is encrypted data (decision 0015). A made-up practice
        // name, written and never read back except to prove it is not printed.
        'name' => 'Statehouse Practice '.$id,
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
 * The state on a tenant's landlord row, read again.
 */
function t11StateOf(Tenant $tenant): ?TenantState
{
    return Tenant::query()->find($tenant->id)?->state;
}

/**
 * The audit entries this test wrote, in order.
 *
 * @return list<AuditEntry>
 */
function t11Entries(int $baseline): array
{
    return AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();
}

it('is registered', function (): void {
    expect(array_keys(Artisan::all()))->toContain('ots:set-tenant-state');
});

it('moves a tenant, audits it once, and never prints the practice name', function (
    TenantState $from,
    TenantState $to,
): void {
    $tenant = t11Tenant($from);
    $baseline = $this->landlordAuditBaseline;

    $exitCode = Artisan::call('ots:set-tenant-state', [
        'tenant' => (string) $tenant->id,
        'state' => $to->value,
        '--reason' => 'ticket OTS-1 says so',
    ]);

    $output = Artisan::output();

    expect($exitCode)->toBe(SetTenantStateCommand::SUCCESS)
        ->and(t11StateOf($tenant))->toBe($to)
        ->and($output)->toContain($from->value)
        ->and($output)->toContain($to->value)
        // Decision 0015: the practice name is never printed. Nor is the reason,
        // which is encrypted because it can hold anything a human types.
        ->and($output)->not->toContain($tenant->name)
        ->and($output)->not->toContain('ticket OTS-1')
        ->and($output)->not->toContain($tenant->database)
        ->and(Tenant::checkCurrent())->toBeFalse();

    // One entry, because none of these moves migrates anything: there is no
    // cross-connection work to bracket with a started entry.
    $entries = t11Entries($baseline);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->action)->toBe(ChangeTenantState::AUDIT_ACTION_CHANGED)
        ->and($entries[0]->tenant_id)->toBe($tenant->id)
        ->and($entries[0]->subject_type)->toBe(ChangeTenantState::AUDIT_SUBJECT)
        ->and($entries[0]->subject_id)->toBe((string) $tenant->id)
        ->and($entries[0]->reason)->toBe('ticket OTS-1 says so')
        ->and($entries[0]->context)->toBe([
            'old_state' => $from->value,
            'new_state' => $to->value,
            'migrations' => 0,
        ]);
})->with([
    'active to read-only' => [TenantState::Active, TenantState::ReadOnly],
    'read-only to suspended' => [TenantState::ReadOnly, TenantState::Suspended],
    'read-only to exited' => [TenantState::ReadOnly, TenantState::Exited],
    'read-only to active' => [TenantState::ReadOnly, TenantState::Active],
]);

it('carries no practice name in the audit entry either', function (): void {
    $tenant = t11Tenant(TenantState::Active);
    $baseline = $this->landlordAuditBaseline;

    Artisan::call('ots:set-tenant-state', [
        'tenant' => (string) $tenant->id,
        'state' => 'read-only',
        '--reason' => 'non-payment',
    ]);

    $entry = t11Entries($baseline)[0];

    expect(json_encode($entry->context, JSON_THROW_ON_ERROR))->not->toContain($tenant->name)
        ->and($entry->reason)->not->toContain($tenant->name)
        ->and($entry->actor_label)->not->toBe($tenant->name);
});

it('names a tenant by subdomain as well as by id', function (): void {
    $tenant = t11Tenant(TenantState::Active, 'by-subdomain');

    $exitCode = Artisan::call('ots:set-tenant-state', [
        'tenant' => 'by-subdomain',
        'state' => 'read-only',
        '--reason' => 'non-payment',
    ]);

    expect($exitCode)->toBe(SetTenantStateCommand::SUCCESS)
        ->and(t11StateOf($tenant))->toBe(TenantState::ReadOnly);
});

it('refuses a move that is not a transition, and changes nothing', function (
    TenantState $from,
    string $to,
): void {
    $tenant = t11Tenant($from);
    $baseline = $this->landlordAuditBaseline;

    $exitCode = Artisan::call('ots:set-tenant-state', [
        'tenant' => (string) $tenant->id,
        'state' => $to,
        '--reason' => 'trying it on',
    ]);

    expect($exitCode)->toBe(SetTenantStateCommand::FAILURE)
        ->and(Artisan::output())->toContain('not a transition this platform makes')
        ->and(t11StateOf($tenant))->toBe($from)
        // Nothing was attempted, so there is nothing to record. The same
        // reading a held migration lock gets.
        ->and(t11Entries($baseline))->toBe([]);
})->with([
    // Decision 0008 moves a practice through read-only rather than past it.
    'active to suspended' => [TenantState::Active, 'suspended'],
    'active to exited' => [TenantState::Active, 'exited'],
    'suspended to exited' => [TenantState::Suspended, 'exited'],
    // No access except the platform admin's exit tools, and no re-entry.
    'exited to active' => [TenantState::Exited, 'active'],
    'exited to read-only' => [TenantState::Exited, 'read-only'],
    'exited to suspended' => [TenantState::Exited, 'suspended'],
]);

it('reports a tenant that is already in that state, audits nothing and succeeds', function (): void {
    $tenant = t11Tenant(TenantState::ReadOnly);
    $baseline = $this->landlordAuditBaseline;

    $exitCode = Artisan::call('ots:set-tenant-state', [
        'tenant' => (string) $tenant->id,
        'state' => 'read-only',
        '--reason' => 'running the runbook step twice',
    ]);

    expect($exitCode)->toBe(SetTenantStateCommand::SUCCESS)
        ->and(Artisan::output())->toContain('already in state [read-only]')
        ->and(t11StateOf($tenant))->toBe(TenantState::ReadOnly)
        ->and(t11Entries($baseline))->toBe([])
        ->and(TenantStateChangeRefusal::SameState->value)->toBe('same_state');
});

it('refuses a state that does not exist, and changes nothing', function (): void {
    $tenant = t11Tenant(TenantState::Active);

    $exitCode = Artisan::call('ots:set-tenant-state', [
        'tenant' => (string) $tenant->id,
        'state' => 'offline',
        '--reason' => 'typo',
    ]);

    $output = Artisan::output();

    expect($exitCode)->toBe(SetTenantStateCommand::FAILURE)
        ->and($output)->toContain('offline')
        // The message lists the four real states, so an operator does not have
        // to go and find them.
        ->and($output)->toContain('active')
        ->and($output)->toContain('read-only')
        ->and($output)->toContain('suspended')
        ->and($output)->toContain('exited')
        ->and(t11StateOf($tenant))->toBe(TenantState::Active);
});

it('refuses a tenant that matches nothing, and changes nothing', function (): void {
    $tenant = t11Tenant(TenantState::Active);

    $exitCode = Artisan::call('ots:set-tenant-state', [
        'tenant' => 'no-such-practice',
        'state' => 'read-only',
        '--reason' => 'typo',
    ]);

    expect($exitCode)->toBe(SetTenantStateCommand::FAILURE)
        ->and(Artisan::output())->toContain('No tenant matches [no-such-practice]')
        ->and(t11StateOf($tenant))->toBe(TenantState::Active);
});

it('refuses a run with no reason when it cannot prompt for one', function (): void {
    $tenant = t11Tenant(TenantState::Active);
    $baseline = $this->landlordAuditBaseline;

    $this->artisan('ots:set-tenant-state', [
        'tenant' => (string) $tenant->id,
        'state' => 'read-only',
        '--no-interaction' => true,
    ])
        // Decision 0008: state changes need a reason and are audited centrally.
        ->expectsOutputToContain('A reason is required')
        ->assertExitCode(SetTenantStateCommand::FAILURE);

    expect(t11StateOf($tenant))->toBe(TenantState::Active)
        ->and(t11Entries($baseline))->toBe([]);
});

it('refuses a blank reason, however it arrives', function (): void {
    $tenant = t11Tenant(TenantState::Active);

    $this->artisan('ots:set-tenant-state', [
        'tenant' => (string) $tenant->id,
        'state' => 'read-only',
        '--reason' => '   ',
    ])
        ->expectsQuestion('Reason for this state change', '  ')
        ->expectsOutputToContain('A reason is required')
        ->assertExitCode(SetTenantStateCommand::FAILURE);

    expect(t11StateOf($tenant))->toBe(TenantState::Active);
});

it('prompts for the reason when none was passed, and stores what was typed', function (): void {
    $tenant = t11Tenant(TenantState::Active);
    $baseline = $this->landlordAuditBaseline;

    $this->artisan('ots:set-tenant-state', [
        'tenant' => (string) $tenant->id,
        'state' => 'read-only',
    ])
        ->expectsQuestion('Reason for this state change', 'arrears, ticket OTS-2')
        ->assertExitCode(SetTenantStateCommand::SUCCESS);

    $entry = t11Entries($baseline)[0];

    expect(t11StateOf($tenant))->toBe(TenantState::ReadOnly)
        ->and($entry->reason)->toBe('arrears, ticket OTS-2');
});

it('refuses a reason longer than the limit, and changes nothing', function (): void {
    $tenant = t11Tenant(TenantState::Active);

    $exitCode = Artisan::call('ots:set-tenant-state', [
        'tenant' => (string) $tenant->id,
        'state' => 'read-only',
        '--reason' => str_repeat('a', SetTenantStateCommand::MAX_REASON_LENGTH + 1),
    ]);

    expect($exitCode)->toBe(SetTenantStateCommand::FAILURE)
        ->and(Artisan::output())->toContain('is a sentence')
        ->and(t11StateOf($tenant))->toBe(TenantState::Active);
});

it('refuses while another run holds the migration lock, and changes nothing', function (): void {
    $tenant = t11Tenant(TenantState::Active);
    $baseline = $this->landlordAuditBaseline;

    $locks = app(MigrationLock::class);
    $foreign = 'web-02:4242:t11';

    expect($locks->take(MigrationLock::KEY_TENANTS, $foreign))->not->toBeNull();

    $exitCode = Artisan::call('ots:set-tenant-state', [
        'tenant' => (string) $tenant->id,
        'state' => 'read-only',
        '--reason' => 'non-payment',
    ]);

    expect($exitCode)->toBe(SetTenantStateCommand::FAILURE)
        ->and(Artisan::output())->toContain('Another run holds the migration lock')
        ->and(t11StateOf($tenant))->toBe(TenantState::Active)
        ->and(t11Entries($baseline))->toBe([]);
});

it('takes the lock for a move that migrates nothing, and gives it back', function (): void {
    // The lock is taken for every transition, not only the ones that migrate: a
    // tenant's state is not something to change under a running migrator. One
    // rule, one test.
    $tenant = t11Tenant(TenantState::Active);
    $locks = app(MigrationLock::class);

    $exitCode = Artisan::call('ots:set-tenant-state', [
        'tenant' => (string) $tenant->id,
        'state' => 'read-only',
        '--reason' => 'non-payment',
    ]);

    expect($exitCode)->toBe(SetTenantStateCommand::SUCCESS)
        // Given back, so the next run takes it.
        ->and($locks->take(MigrationLock::KEY_TENANTS, 'web-02:4243:t11'))->not->toBeNull();
});
