<?php

declare(strict_types=1);

use Illuminate\Console\OutputStyle;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\ProvisioningConnection;
use OpenTibbStack\Core\Database\TenantAccountHost;
use OpenTibbStack\Core\Database\TenantDatabaseProvisioner;
use OpenTibbStack\Core\Enums\TenantCreationStep;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Exceptions\TenantCreationFailed;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use OpenTibbStack\Core\Tenancy\TenantMigrations;
use OpenTibbStack\Core\Tenancy\TenantWriteGate;
use Tests\Support\CreatesTenantsForReal;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * What a failed tenant creation leaves behind (Phase 1 deliverable 4, task T6).
 *
 * Every step is failed for real where MySQL can be made to fail it, and through
 * a substituted collaborator where it cannot. There is no test-only branch and
 * no test hook anywhere in the production code: the two substituted classes are
 * internal, unsealed classes resolved from the container, and what is replaced
 * is the whole step rather than something inside it.
 *
 *  - row:         a subdomain that is already taken. Real.
 *  - database:    the database already exists on the server. Real.
 *  - account:     the MySQL account already exists. Real.
 *  - grants:      substituted. A GRANT the provisioning account is allowed to
 *                 issue cannot be made to fail from outside without taking
 *                 privileges away from the developer's own MySQL account, which
 *                 a test must not do.
 *  - migrations:  substituted. Phase 1 ships no tenant migration, so there is
 *                 nothing that could fail; task T3a is what adds the first one.
 *  - activation:  a substituted audit log that refuses the completion entry.
 *                 Real in shape: an audit write inside the transaction is
 *                 exactly what can fail there.
 */

uses(RefreshesLandlordDatabase::class, CreatesTenantsForReal::class);

/**
 * A provisioner whose GRANT fails. Everything else is the real thing.
 */
final class T6FailingGrantProvisioner extends TenantDatabaseProvisioner
{
    public const string MESSAGE = 'the grant was refused by the server';

    public function grantOnDatabase(string $database, string $account): void
    {
        throw new RuntimeException(self::MESSAGE);
    }
}

/**
 * A migration step that fails.
 */
final class T6FailingTenantMigrations extends TenantMigrations
{
    public const string MESSAGE = 'a tenant migration failed';

    public function runFor(Tenant $tenant, ?OutputStyle $output = null, array $options = []): array
    {
        throw new RuntimeException(self::MESSAGE);
    }
}

/**
 * An audit log that refuses one action and writes every other one for real.
 */
final class T6RefusingAudit implements WritesAudit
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

beforeEach(function (): void {
    $this->prepareRealTenantCreation();
});

afterEach(function (): void {
    $this->cleanUpRealTenants();
});

/**
 * Replace one collaborator and rebuild the action around it.
 */
function creationWith(?TenantDatabaseProvisioner $provisioner = null, ?TenantMigrations $migrations = null, ?WritesAudit $audit = null): CreateTenant
{
    if ($provisioner !== null) {
        app()->instance(TenantDatabaseProvisioner::class, $provisioner);
    }

    if ($migrations !== null) {
        app()->instance(TenantMigrations::class, $migrations);
    }

    if ($audit !== null) {
        app()->instance(WritesAudit::class, $audit);
    }

    app()->forgetInstance(CreateTenant::class);

    return app(CreateTenant::class);
}

function failingGrantProvisioner(): T6FailingGrantProvisioner
{
    return new T6FailingGrantProvisioner(
        static fn (): DatabaseManager => app(DatabaseManager::class),
        app(ProvisioningConnection::class),
        app(TenantAccountHost::class),
        'testing',
    );
}

/**
 * The last audit entry written, which on every path here is the failure entry.
 */
function lastAuditEntry(): ?AuditEntry
{
    return AuditEntry::query()->orderByDesc('id')->first();
}

it('leaves nothing at all when the row cannot be written', function (): void {
    app(CreateTenant::class)->create('First Practice', 'collision');

    $wouldHaveBeen = $this->expectedDatabase($this->nextTenantId + 1);

    expect(fn (): Tenant => app(CreateTenant::class)->create('Second Practice', 'collision'))
        ->toThrow(TenantCreationFailed::class, 'already taken');

    expect(Tenant::query()->count())->toBe(1)
        ->and($this->databaseExists($wouldHaveBeen))->toBeFalse();

    // Audited with no tenant to point at, because the row rolled back.
    $failure = lastAuditEntry();

    expect($failure?->getAttribute('action'))->toBe(CreateTenant::AUDIT_ACTION_FAILED)
        ->and($failure?->getAttribute('tenant_id'))->toBeNull()
        ->and($failure?->getAttribute('subject_id'))->toBeNull()
        ->and($failure?->getAttribute('context'))->toBe([
            'step' => TenantCreationStep::Row->value,
            'subdomain' => 'collision',
            'cleaned' => [],
        ]);
});

it('keeps the suspended row and creates nothing when the database is taken', function (): void {
    $database = $this->expectedDatabase();

    $this->occupyDatabase($database);

    expect(fn (): Tenant => app(CreateTenant::class)->create('Occupied Practice', 'occupied'))
        ->toThrow(TenantCreationFailed::class, 'at the [database] step');

    $tenant = Tenant::query()->sole();

    expect($tenant->getAttribute('state'))->toBe(TenantState::Suspended)
        ->and($tenant->getAttribute('database'))->toBe($database)
        // The database that was already there is untouched, and no account was
        // made for a tenant that has no database of its own.
        ->and($this->tablesIn($database))->toBe([])
        ->and($this->accountExists($this->expectedAccount()))->toBeFalse();

    $failure = lastAuditEntry();

    expect($failure?->getAttribute('action'))->toBe(CreateTenant::AUDIT_ACTION_FAILED)
        ->and($failure?->getAttribute('tenant_id'))->toBe((int) $tenant->getKey())
        ->and($failure?->getAttribute('context'))->toBe([
            'step' => TenantCreationStep::Database->value,
            'subdomain' => 'occupied',
            'database' => $database,
            'db_username' => $this->expectedAccount(),
            'cleaned' => [],
        ]);
});

it('never adopts an account that already exists, and leaves the empty database behind', function (): void {
    $account = $this->expectedAccount();

    $this->occupyAccount($account);

    expect(fn (): Tenant => app(CreateTenant::class)->create('Taken Account Practice', 'taken-account'))
        ->toThrow(TenantCreationFailed::class, 'at the [account] step');

    $tenant = Tenant::query()->sole();

    expect($tenant->getAttribute('state'))->toBe(TenantState::Suspended)
        // The database was created before the account step, and nothing may
        // drop it (task T-A1). It is left empty for the orphan detector.
        ->and($this->databaseExists($this->expectedDatabase()))->toBeTrue()
        ->and($this->tablesIn($this->expectedDatabase()))->toBe([])
        // The account that was already there is not dropped: this creation did
        // not make it, and ALTER USER would have hijacked a live credential.
        ->and($this->accountExists($account))->toBeTrue()
        ->and(lastAuditEntry()?->getAttribute('context'))->toBe([
            'step' => TenantCreationStep::Account->value,
            'subdomain' => 'taken-account',
            'database' => $this->expectedDatabase(),
            'db_username' => $account,
            'cleaned' => [],
        ]);
});

it('drops the account it made when the grant fails', function (): void {
    expect(fn (): Tenant => creationWith(provisioner: failingGrantProvisioner())
        ->create('Ungranted Practice', 'ungranted'))
        ->toThrow(TenantCreationFailed::class, 'at the [grants] step');

    $tenant = Tenant::query()->sole();

    expect($tenant->getAttribute('state'))->toBe(TenantState::Suspended)
        ->and($this->databaseExists($this->expectedDatabase()))->toBeTrue()
        ->and($this->accountExists($this->expectedAccount()))->toBeFalse()
        ->and(lastAuditEntry()?->getAttribute('context'))->toBe([
            'step' => TenantCreationStep::Grants->value,
            'subdomain' => 'ungranted',
            'database' => $this->expectedDatabase(),
            'db_username' => $this->expectedAccount(),
            'cleaned' => ['account'],
        ]);
});

it('drops the account and empties the database when the migrations fail', function (): void {
    $migrations = new T6FailingTenantMigrations(app(Migrator::class), app(), app(TenantWriteGate::class));

    expect(fn (): Tenant => creationWith(migrations: $migrations)->create('Unmigrated Practice', 'unmigrated'))
        ->toThrow(TenantCreationFailed::class, 'at the [migrations] step');

    $tenant = Tenant::query()->sole();

    expect($tenant->getAttribute('state'))->toBe(TenantState::Suspended)
        ->and($this->databaseExists($this->expectedDatabase()))->toBeTrue()
        ->and($this->tablesIn($this->expectedDatabase()))->toBe([])
        ->and($this->accountExists($this->expectedAccount()))->toBeFalse()
        // No tables were written before the failure, so the rollback reports
        // the account only. It says what it removed, never what it meant to.
        ->and(lastAuditEntry()?->getAttribute('context'))->toBe([
            'step' => TenantCreationStep::Migrations->value,
            'subdomain' => 'unmigrated',
            'database' => $this->expectedDatabase(),
            'db_username' => $this->expectedAccount(),
            'cleaned' => ['account'],
        ]);
});

it('leaves a complete but suspended tenant when the activation cannot be audited', function (): void {
    $audit = new T6RefusingAudit(app(WritesAudit::class), CreateTenant::AUDIT_ACTION_CREATED);

    expect(fn (): Tenant => creationWith(audit: $audit)->create('Unactivated Practice', 'unactivated'))
        ->toThrow(TenantCreationFailed::class, 'at the [activation] step');

    $tenant = Tenant::query()->sole();

    // The transaction rolled back, so the row is still suspended: the state
    // change and its audit entry land together or not at all.
    expect($tenant->getAttribute('state'))->toBe(TenantState::Suspended)
        // Nothing was torn down. The tenant works; what is missing is the flip,
        // which a platform admin makes with a state command (task T11). No code
        // path deletes a tenant database (decision 0008).
        ->and($this->databaseExists($this->expectedDatabase()))->toBeTrue()
        ->and($this->tablesIn($this->expectedDatabase()))->toBe(['migrations'])
        ->and($this->accountExists($this->expectedAccount()))->toBeTrue();

    $tenant->makeCurrent();

    expect(DB::connection(TenantConnection::NAME)->getDatabaseName())->toBe($this->expectedDatabase());
});

it('still reports the creation failure when the failure itself cannot be audited', function (): void {
    $audit = new T6RefusingAudit(app(WritesAudit::class), CreateTenant::AUDIT_ACTION_FAILED);

    // The grant fails, and then the entry that would record that cannot be
    // written either. The operator's problem is the first failure, so that is
    // what surfaces; the audit failure is reported and logged.
    expect(fn (): Tenant => creationWith(provisioner: failingGrantProvisioner(), audit: $audit)
        ->create('Unaudited Practice', 'unaudited'))
        ->toThrow(TenantCreationFailed::class, 'at the [grants] step');

    $tenant = Tenant::query()->sole();

    expect($tenant->getAttribute('state'))->toBe(TenantState::Suspended)
        // The rollback still ran.
        ->and($this->accountExists($this->expectedAccount()))->toBeFalse()
        // And no failure entry exists, because the write that would have made
        // it is the one that was refused.
        ->and(AuditEntry::query()->where('action', CreateTenant::AUDIT_ACTION_FAILED)->count())->toBe(0);
});

it('refuses a practice name that is empty once trimmed', function (): void {
    expect(fn (): Tenant => app(CreateTenant::class)->create('   ', 'unstorable'))
        ->toThrow(TenantCreationFailed::class, 'between 1 and 190 characters')
        ->and(Tenant::query()->count())->toBe(0);
});

it('refuses a practice name that is too long, without quoting it back', function (): void {
    $name = str_repeat('a', 191);

    try {
        app(CreateTenant::class)->create($name, 'unstorable');

        $this->fail('The creation should have been refused.');
    } catch (TenantCreationFailed $failure) {
        // The length is reported and the value is not: the name is treated as
        // encrypted data (decision 0015).
        expect($failure->step)->toBe(TenantCreationStep::Row)
            ->and($failure->getMessage())->toContain('191')
            ->and($failure->getMessage())->not->toContain($name)
            ->and(Tenant::query()->count())->toBe(0);
    }
});
