<?php

declare(strict_types=1);

use Illuminate\Cache\Lock;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Redis;
use OpenTibbStack\Core\Console\MigrationLock;
use OpenTibbStack\Core\Console\SetTenantStateCommand;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Enums\TenantStateChangeRefusal;
use OpenTibbStack\Core\Exceptions\TenantStateChangeRefused;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\ChangeTenantState;
use Tests\Support\RefreshesLandlordDatabase;
use Tests\Support\SpyTenantMigrations;

// RuntimeException below needs no use statement: this file has no namespace, and
// importing a global class from the global namespace is a no-op that raises a
// PHP warning the test runner turns into a failure.

/*
 * Bringing a resumed tenant's schema up to date before anything is admitted for
 * it (decision 0008, MASTERPLAN Phase 1 task T11).
 *
 * `ots:migrate-tenants` covers active and read-only tenants by default, so a
 * tenant that has been suspended can be behind on schema when it comes back.
 * This file is the proof that the state command closes that: the migration runs
 * **while the tenant's row still holds the state it is leaving**, and the state
 * is written last — so there is no interval in which the state serves work and
 * the schema is behind.
 *
 * **No tenant database is created by this file.** The migration step is a spy
 * (`Tests\Support\SpyTenantMigrations`) resolved from the container and replaced
 * whole, exactly as the task T6 creation-failure tests and
 * `tests/Feature/MigrateTenantsSelectionTest.php` do it. There is no test-only
 * branch in the command, in `ChangeTenantState` or in `TenantMigrations`.
 * `tests/Feature/TenantWriteGateTest.php` is where a real migration runs inside
 * a real non-active tenant, through the real window.
 *
 * The rows carry database and account names that look right and exist nowhere,
 * ending in `_absent` rather than `_testing`.
 */

uses(RefreshesLandlordDatabase::class);

afterEach(function (): void {
    Tenant::forgetCurrent();
});

/**
 * An audit log that refuses one action and writes every other one for real.
 *
 * The same shape `tests/Feature/CreateTenantFailureTest.php` uses for the
 * equivalent proof about `CreateTenant::activate()`.
 */
final class T11RefusingAudit implements WritesAudit
{
    public const string MESSAGE = 'the audit entry could not be written';

    public function __construct(
        private readonly WritesAudit $real,
        private readonly string $refuses,
    ) {}

    /**
     * @param  array<array-key, mixed>  $context
     */
    public function write(
        string $action,
        string $subjectType,
        ?string $subjectId = null,
        ?int $tenantId = null,
        ?string $reason = null,
        array $context = [],
    ): void {
        if ($action === $this->refuses) {
            throw new RuntimeException(self::MESSAGE);
        }

        $this->real->write($action, $subjectType, $subjectId, $tenantId, $reason, $context);
    }
}

/**
 * Write one tenant row by hand, with no database behind it.
 */
function t11ResumeTenant(TenantState $state, string $subdomain = 'resumehouse'): Tenant
{
    $id = random_int(6_100_000, 6_999_999);

    $tenant = new Tenant;

    $tenant->forceFill([
        'id' => $id,
        // tenants.name is encrypted data (decision 0015).
        'name' => 'Resume Practice '.$id,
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
 * The audit entries this test wrote, in order.
 *
 * @return list<AuditEntry>
 */
function t11ResumeEntries(int $baseline): array
{
    return AuditEntry::query()->where('id', '>', $baseline)->orderBy('id')->get()->all();
}

/**
 * The actions of the audit entries this test wrote, in order.
 *
 * @return list<string>
 */
function t11ResumeActions(int $baseline): array
{
    return array_map(
        static fn (AuditEntry $entry): string => $entry->action,
        t11ResumeEntries($baseline),
    );
}

/**
 * Run the command for one tenant and hand back its exit code.
 */
function t11Resume(Tenant $tenant, TenantState $to, string $reason = 'paid up, ticket OTS-3'): int
{
    return Artisan::call('ots:set-tenant-state', [
        'tenant' => (string) $tenant->id,
        'state' => $to->value,
        '--reason' => $reason,
    ]);
}

/**
 * The action, built around a given migration step and audit log.
 *
 * Built rather than resolved, so a test can replace one collaborator without
 * touching the container's own wiring.
 */
function t11Action(SpyTenantMigrations $spy, ?WritesAudit $audit = null): ChangeTenantState
{
    return new ChangeTenantState(
        $audit ?? app(WritesAudit::class),
        $spy,
        app(DatabaseManager::class),
    );
}

/**
 * A really held `MigrationLock::KEY_TENANTS`, as the command hands one in.
 */
function t11HeldLock(): Lock
{
    $lock = app(MigrationLock::class)->take(MigrationLock::KEY_TENANTS);

    if ($lock === null) {
        throw new RuntimeException('The migration lock could not be taken for this test.');
    }

    return $lock;
}

/**
 * Move a tenant's row behind the model a test is holding, the way another
 * operator would while this one was typing a reason.
 */
function t11MoveTheRow(Tenant $tenant, TenantState $to): void
{
    Tenant::query()->where('id', $tenant->id)->update(['state' => $to->value]);
}

it('migrates a resumed tenant while its row still holds the state it is leaving', function (TenantState $to): void {
    $tenant = t11ResumeTenant(TenantState::Suspended);
    $spy = SpyTenantMigrations::install();
    $baseline = $this->landlordAuditBaseline;

    $exitCode = t11Resume($tenant, $to);

    expect($exitCode)->toBe(SetTenantStateCommand::SUCCESS)
        // The ordering proof, read off the landlord row inside runFor() rather
        // than off the model the code under test holds.
        ->and($spy->stateAtRun)->toBe([TenantState::Suspended])
        ->and($spy->reached)->toBe([$tenant->id])
        ->and($spy->ran)->toBe([$tenant->id])
        // And the state is written afterwards, which is the only thing that
        // admits a request, a queued job or a scheduled turn for this tenant.
        ->and(Tenant::query()->find($tenant->id)?->state)->toBe($to)
        ->and(Tenant::checkCurrent())->toBeFalse();

    // Two entries, in order: the started entry is committed before the
    // migration, because the schema change is in a tenant database and the
    // entry is in the landlord database — two connections, two transactions.
    expect(t11ResumeActions($baseline))->toBe([
        ChangeTenantState::AUDIT_ACTION_STARTED,
        ChangeTenantState::AUDIT_ACTION_CHANGED,
    ]);

    $entries = t11ResumeEntries($baseline);

    expect($entries[0]->context)->toBe([
        'old_state' => TenantState::Suspended->value,
        'new_state' => $to->value,
    ])
        ->and($entries[1]->context)->toBe([
            'old_state' => TenantState::Suspended->value,
            'new_state' => $to->value,
            'migrations' => 1,
        ])
        ->and($entries[0]->reason)->toBe('paid up, ticket OTS-3')
        ->and($entries[1]->reason)->toBe('paid up, ticket OTS-3');
})->with([
    'suspended to read-only' => [TenantState::ReadOnly],
    'suspended to active' => [TenantState::Active],
]);

it('migrates nothing when both states already admit work', function (TenantState $from, TenantState $to): void {
    // A tenant moving between active and read-only is already serving requests
    // and is already covered by ots:migrate-tenants, so there is no drift to
    // close — and running DDL on a live practice's database as a side effect of
    // restricting its writes is not something an operator asked for.
    $tenant = t11ResumeTenant($from);
    $spy = SpyTenantMigrations::install();
    $baseline = $this->landlordAuditBaseline;

    $exitCode = t11Resume($tenant, $to, 'non-payment');

    expect($exitCode)->toBe(SetTenantStateCommand::SUCCESS)
        ->and($spy->reached)->toBe([])
        ->and($spy->ran)->toBe([])
        ->and(Tenant::query()->find($tenant->id)?->state)->toBe($to)
        // No cross-connection work, so no started entry to bracket it with.
        ->and(t11ResumeActions($baseline))->toBe([ChangeTenantState::AUDIT_ACTION_CHANGED]);
})->with([
    'active to read-only' => [TenantState::Active, TenantState::ReadOnly],
    'read-only to active' => [TenantState::ReadOnly, TenantState::Active],
]);

it('migrates nothing on the way into a state that admits no work', function (TenantState $to): void {
    $tenant = t11ResumeTenant(TenantState::ReadOnly);
    $spy = SpyTenantMigrations::install();

    expect(t11Resume($tenant, $to, 'non-payment'))->toBe(SetTenantStateCommand::SUCCESS)
        ->and($spy->ran)->toBe([])
        ->and(Tenant::query()->find($tenant->id)?->state)->toBe($to);
})->with([
    'read-only to suspended' => [TenantState::Suspended],
    'read-only to exited' => [TenantState::Exited],
]);

it('reports a tenant with nothing pending as resumed, with no migrations', function (): void {
    $tenant = t11ResumeTenant(TenantState::Suspended);
    $spy = SpyTenantMigrations::install();
    $spy->reports = [];
    $baseline = $this->landlordAuditBaseline;

    expect(t11Resume($tenant, TenantState::Active))->toBe(SetTenantStateCommand::SUCCESS)
        ->and($spy->ran)->toBe([$tenant->id])
        ->and(Tenant::query()->find($tenant->id)?->state)->toBe(TenantState::Active);

    $entries = t11ResumeEntries($baseline);

    expect($entries[1]->context['migrations'] ?? null)->toBe(0);
});

it('leaves a tenant it cannot reach in the state it was in', function (): void {
    $tenant = t11ResumeTenant(TenantState::Suspended);
    $spy = SpyTenantMigrations::install();
    $spy->unreachable = [$tenant->id];
    $baseline = $this->landlordAuditBaseline;

    $exitCode = t11Resume($tenant, TenantState::Active);
    $output = Artisan::output();

    expect($exitCode)->toBe(SetTenantStateCommand::FAILURE)
        ->and($output)->toContain('could not reach its own database')
        // Nothing is repaired: no database is created, no account is created,
        // no grant is issued.
        ->and($output)->toContain('Nothing was created, dropped or repaired')
        ->and($output)->not->toContain($tenant->name)
        // The migration never ran, because the probe refused first.
        ->and($spy->ran)->toBe([])
        ->and(Tenant::query()->find($tenant->id)?->state)->toBe(TenantState::Suspended);

    $entries = t11ResumeEntries($baseline);

    expect(t11ResumeActions($baseline))->toBe([
        ChangeTenantState::AUDIT_ACTION_STARTED,
        ChangeTenantState::AUDIT_ACTION_FAILED,
    ])
        ->and($entries[1]->context)->toBe([
            'old_state' => TenantState::Suspended->value,
            'new_state' => TenantState::Active->value,
            'refusal' => TenantStateChangeRefusal::Unreachable->value,
            'failed_at' => ChangeTenantState::FAILED_AT_CONNECTION,
        ]);
});

it('leaves a tenant whose migration failed in the state it was in, and says the DDL is still there', function (): void {
    $tenant = t11ResumeTenant(TenantState::Suspended);
    $spy = SpyTenantMigrations::install();
    $spy->failing = [$tenant->id];
    $baseline = $this->landlordAuditBaseline;

    $exitCode = t11Resume($tenant, TenantState::Active);
    $output = Artisan::output();

    expect($exitCode)->toBe(SetTenantStateCommand::FAILURE)
        ->and($output)->toContain('A tenant migration failed')
        // MySQL does not roll back DDL, and an operator has to be told so.
        ->and($output)->toContain('MySQL does not roll back schema changes')
        ->and($output)->not->toContain($tenant->name)
        ->and($spy->ran)->toBe([$tenant->id])
        ->and(Tenant::query()->find($tenant->id)?->state)->toBe(TenantState::Suspended);

    $entries = t11ResumeEntries($baseline);

    expect(t11ResumeActions($baseline))->toBe([
        ChangeTenantState::AUDIT_ACTION_STARTED,
        ChangeTenantState::AUDIT_ACTION_FAILED,
    ])
        ->and($entries[1]->context['failed_at'] ?? null)->toBe(ChangeTenantState::FAILED_AT_MIGRATION)
        ->and($entries[1]->context['refusal'] ?? null)->toBe(TenantStateChangeRefusal::MigrationFailed->value);
});

it('does not write the state when the migration lock expired under the migration', function (): void {
    // One tenant is one unit of work, and the lock is refreshed between units
    // of work and never during one — so a migration slower than the whole TTL
    // loses the lock while it is still running. Ownership is re-checked after
    // the migration and before the state is written, and a run that can no
    // longer prove it was alone leaves the state alone.
    $tenant = t11ResumeTenant(TenantState::Suspended);
    $spy = SpyTenantMigrations::install();
    $baseline = $this->landlordAuditBaseline;

    $spy->duringRun = static function (): void {
        // What an expired TTL looks like to the refresh: the key is not there,
        // so the Lua script finds no owner to match and returns zero.
        Redis::connection(MigrationLock::CONNECTION)->command('del', [MigrationLock::KEY_TENANTS]);
    };

    $exitCode = t11Resume($tenant, TenantState::Active);
    $output = Artisan::output();

    expect($exitCode)->toBe(SetTenantStateCommand::FAILURE)
        ->and($output)->toContain('could not be refreshed')
        // The TTL advice, in the words the platform already uses for it.
        ->and($output)->toContain(MigrationLock::TTL_ENV_KEY)
        ->and($spy->ran)->toBe([$tenant->id])
        ->and(Tenant::query()->find($tenant->id)?->state)->toBe(TenantState::Suspended);

    $entries = t11ResumeEntries($baseline);

    expect($entries[1]->context['failed_at'] ?? null)->toBe(ChangeTenantState::FAILED_AT_LOCK)
        ->and($entries[1]->context['refusal'] ?? null)->toBe(TenantStateChangeRefusal::LockLost->value);
});

it('writes nothing when the tenant row went while the migration ran', function (): void {
    $tenant = t11ResumeTenant(TenantState::Suspended);
    $spy = SpyTenantMigrations::install();
    $baseline = $this->landlordAuditBaseline;
    $id = $tenant->id;

    $spy->duringRun = static function () use ($id): void {
        Tenant::query()->where('id', $id)->delete();
    };

    $exitCode = t11Resume($tenant, TenantState::Active);

    expect($exitCode)->toBe(SetTenantStateCommand::FAILURE)
        ->and(Artisan::output())->toContain('was gone by the time')
        ->and(Tenant::query()->find($id))->toBeNull();

    $entries = t11ResumeEntries($baseline);

    expect(t11ResumeActions($baseline))->toBe([
        ChangeTenantState::AUDIT_ACTION_STARTED,
        ChangeTenantState::AUDIT_ACTION_FAILED,
    ])
        ->and($entries[1]->context['refusal'] ?? null)->toBe(TenantStateChangeRefusal::TenantGone->value)
        ->and($entries[1]->context['failed_at'] ?? null)->toBe(ChangeTenantState::FAILED_AT_WRITE);
});

it('writes nothing when something else changed the state while the migration ran', function (): void {
    // The move was decided from a state the tenant is no longer in, so whether
    // it still applies is an operator's call and not this run's.
    $tenant = t11ResumeTenant(TenantState::Suspended);
    $spy = SpyTenantMigrations::install();
    $baseline = $this->landlordAuditBaseline;
    $id = $tenant->id;

    $spy->duringRun = static function () use ($id): void {
        $other = Tenant::query()->findOrFail($id);
        $other->forceFill(['state' => TenantState::Exited]);
        $other->save();
    };

    $exitCode = t11Resume($tenant, TenantState::Active);
    $output = Artisan::output();

    expect($exitCode)->toBe(SetTenantStateCommand::FAILURE)
        ->and($output)->toContain('from state [suspended]')
        ->and($output)->toContain('in state [exited]')
        // Left as the other writer left it, not put back and not overwritten.
        ->and(Tenant::query()->find($id)?->state)->toBe(TenantState::Exited);

    $entries = t11ResumeEntries($baseline);

    expect($entries[1]->context['refusal'] ?? null)
        ->toBe(TenantStateChangeRefusal::StateChangedUnderUs->value)
        ->and($entries[1]->context['failed_at'] ?? null)->toBe(ChangeTenantState::FAILED_AT_WRITE);
});

/*
 * The state is read under the lock, not taken from the model the caller holds.
 *
 * The command resolves a tenant, prompts for a reason and only then takes the
 * lock, so the model it hands in can be minutes old. These four call the action
 * directly, with a genuinely held lock and a deliberately stale model, which is
 * the only way to put a state change between the two.
 *
 * Each asserts that the migration step was never reached: a run that decided
 * from the stale model would have migrated a practice's database before the
 * compare-and-set found out, and MySQL does not roll back DDL.
 */

it('refuses a move that is no longer a transition, and migrates nothing', function (): void {
    $tenant = t11ResumeTenant(TenantState::Suspended);
    $spy = SpyTenantMigrations::install();
    $baseline = $this->landlordAuditBaseline;

    // Another operator took the practice out while this one was typing.
    t11MoveTheRow($tenant, TenantState::Exited);

    $lock = t11HeldLock();

    try {
        expect(fn (): mixed => t11Action($spy)->change($tenant, TenantState::Active, 'paid up', $lock))
            ->toThrow(TenantStateChangeRefused::class, 'not a transition');
    } finally {
        $lock->release();
    }

    expect($tenant->state)->toBe(TenantState::Suspended)
        // Decided from the row, which says exited, and exited has no way back.
        ->and(Tenant::query()->find($tenant->id)?->state)->toBe(TenantState::Exited)
        ->and($spy->reached)->toBe([])
        ->and($spy->ran)->toBe([])
        // Nothing was attempted, so there is nothing to record.
        ->and(t11ResumeEntries($baseline))->toBe([]);
});

it('reports same-state from the row even when the model disagrees, and migrates nothing', function (): void {
    $tenant = t11ResumeTenant(TenantState::Suspended);
    $spy = SpyTenantMigrations::install();
    $baseline = $this->landlordAuditBaseline;

    // Another operator already resumed it.
    t11MoveTheRow($tenant, TenantState::Active);

    $lock = t11HeldLock();

    try {
        $result = t11Action($spy)->change($tenant, TenantState::Active, 'paid up', $lock);
    } finally {
        $lock->release();
    }

    expect($result->refusal)->toBe(TenantStateChangeRefusal::SameState)
        ->and($result->changed())->toBeFalse()
        // The state reported is the row's, not the stale model's.
        ->and($result->from)->toBe(TenantState::Active)
        ->and($tenant->state)->toBe(TenantState::Suspended)
        ->and(Tenant::query()->find($tenant->id)?->state)->toBe(TenantState::Active)
        ->and($spy->reached)->toBe([])
        ->and($spy->ran)->toBe([])
        ->and(t11ResumeEntries($baseline))->toBe([]);
});

it('refuses a tenant whose row went before the lock was held, and migrates nothing', function (): void {
    $tenant = t11ResumeTenant(TenantState::Suspended);
    $spy = SpyTenantMigrations::install();
    $baseline = $this->landlordAuditBaseline;
    $id = $tenant->id;

    Tenant::query()->where('id', $id)->delete();

    $lock = t11HeldLock();
    $refusal = null;

    try {
        t11Action($spy)->change($tenant, TenantState::Active, 'paid up', $lock);
    } catch (TenantStateChangeRefused $thrown) {
        $refusal = $thrown;
    } finally {
        $lock->release();
    }

    expect($refusal)->toBeInstanceOf(TenantStateChangeRefused::class)
        ->and($refusal?->reason)->toBe(TenantStateChangeRefusal::TenantGone)
        // The run never learned which state the tenant was in, and the state the
        // stale model claimed is not a fact about the tenant.
        ->and($refusal?->from)->toBeNull()
        ->and($refusal?->getMessage())->toContain('was gone when this run read it')
        ->and($spy->reached)->toBe([])
        ->and($spy->ran)->toBe([])
        ->and(Tenant::query()->find($id))->toBeNull()
        ->and(t11ResumeEntries($baseline))->toBe([]);
});

it('leaves the state unchanged when the state_changed entry cannot be written', function (): void {
    // The "one landlord transaction" claim, proved rather than asserted in a
    // docblock: an audited change that commits while its audit entry does not is
    // exactly what AGENTS.md rule 18 forbids.
    //
    // active to read-only migrates nothing, so the only entry this run writes is
    // the one that throws.
    $tenant = t11ResumeTenant(TenantState::Active);
    $spy = SpyTenantMigrations::install();
    $baseline = $this->landlordAuditBaseline;

    $audit = new T11RefusingAudit(app(WritesAudit::class), ChangeTenantState::AUDIT_ACTION_CHANGED);
    $lock = t11HeldLock();

    try {
        expect(fn (): mixed => t11Action($spy, $audit)->change($tenant, TenantState::ReadOnly, 'non-payment', $lock))
            ->toThrow(RuntimeException::class, T11RefusingAudit::MESSAGE);
    } finally {
        $lock->release();
    }

    // The transaction rolled back, so the row is still active: the state change
    // and its entry land together or not at all.
    expect(Tenant::query()->find($tenant->id)?->state)->toBe(TenantState::Active)
        ->and(t11ResumeEntries($baseline))->toBe([])
        ->and($spy->ran)->toBe([]);
});
