<?php

declare(strict_types=1);

use Illuminate\Console\OutputStyle;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Access\RoleGrants;
use OpenTibbStack\Core\Console\LandlordMigrations;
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
use OpenTibbStack\Core\Tenancy\SeedTenantDefaults;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use OpenTibbStack\Core\Tenancy\TenantMigrations;
use OpenTibbStack\Core\Tenancy\TenantWriteGate;
use Tests\Support\CleansLandlordRows;
use Tests\Support\CreatesTenantsForReal;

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
 *  - seeding:     substituted, two ways (task T5). A seeder that throws, and a
 *                 real seeder whose audit entry is refused — the second is the
 *                 shape rule 18 cares about, because the rows commit before the
 *                 entries are written.
 *  - activation:  a substituted audit log that refuses the completion entry.
 *                 Real in shape: an audit write inside the transaction is
 *                 exactly what can fail there.
 */

uses(CleansLandlordRows::class, CreatesTenantsForReal::class);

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
 * A migration step that fails the way the driver fails: with a real
 * QueryException, carrying a real statement and a real binding.
 *
 * Phase 1 ships no tenant migration, so a migration cannot be made to fail on
 * its own. What is being tested is not the migration but what `CreateTenant`
 * does with a `QueryException` it catches, and for that the exception has to be
 * the genuine article rather than one constructed here.
 */
final class T6QueryFailingTenantMigrations extends TenantMigrations
{
    public const string BINDING = 'binding-value-that-must-not-appear';

    public function runFor(Tenant $tenant, ?OutputStyle $output = null, array $options = []): array
    {
        DB::connection(LandlordMigrations::CONNECTION)
            ->table('tenants')
            ->where('no_such_column', self::BINDING)
            ->get();

        return [];
    }
}

/**
 * A seeding step that fails (task T5).
 *
 * Step 7 writes rows inside the new tenant's database, so what it leaves behind
 * is the migration step's story with one more thing in it: the seeded rows go
 * with the tables the rollback drops, which is what keeps `AGENTS.md` rule 18
 * true when the audit write is the thing that failed.
 */
final class T5FailingSeedTenantDefaults extends SeedTenantDefaults
{
    public const string MESSAGE = 'seeding the tenant defaults failed';

    public function seed(Tenant $tenant): void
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
function creationWith(
    ?TenantDatabaseProvisioner $provisioner = null,
    ?TenantMigrations $migrations = null,
    ?WritesAudit $audit = null,
    ?SeedTenantDefaults $defaults = null,
): CreateTenant {
    if ($provisioner !== null) {
        app()->instance(TenantDatabaseProvisioner::class, $provisioner);
    }

    if ($migrations !== null) {
        app()->instance(TenantMigrations::class, $migrations);
    }

    if ($audit !== null) {
        app()->instance(WritesAudit::class, $audit);
    }

    if ($defaults !== null) {
        app()->instance(SeedTenantDefaults::class, $defaults);
    }

    app()->forgetInstance(CreateTenant::class);

    return app(CreateTenant::class);
}

/**
 * A seeding step that fails, built with the real collaborators (task T5).
 */
function failingSeeder(): T5FailingSeedTenantDefaults
{
    return new T5FailingSeedTenantDefaults(
        app(WritesAudit::class),
        app(RoleGrants::class),
        app(TenantWriteGate::class),
        app(DatabaseManager::class),
    );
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

/**
 * Every message in an exception's chain, the top one first.
 *
 * A failure is only as clean as its chain: the message an operator reads is the
 * top one, but the whole chain is what the exception handler writes to the log
 * (AGENTS.md rules 11 and 12).
 *
 * @return list<string>
 */
function creationFailureChain(Throwable $failure): array
{
    $messages = [];

    for ($link = $failure; $link !== null; $link = $link->getPrevious()) {
        $messages[] = $link->getMessage();
    }

    return $messages;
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

it('carries nothing from the driver out of a refused tenant row', function (): void {
    // Task T12b. The insert's bindings are the practice name and the subdomain,
    // and MySQL's own message for the commonest cause names the colliding
    // subdomain back. Neither may leave here, in the message or under it.
    app(CreateTenant::class)->create('First Practice', 'collision');

    $caught = null;

    try {
        app(CreateTenant::class)->create('Second Practice', 'collision');
    } catch (TenantCreationFailed $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(TenantCreationFailed::class);

    $messages = creationFailureChain($caught);
    $chain = implode("\n", $messages);

    expect($messages)->toHaveCount(2)
        ->and($chain)->not->toContain('Second Practice')
        ->and($chain)->not->toContain('collision')
        ->and($chain)->not->toContain('Duplicate entry')
        ->and($chain)->not->toContain('insert into')
        ->and($chain)->not->toContain((string) config('database.connections.'.LandlordMigrations::CONNECTION.'.database'))
        // What is left is the pair that says what MySQL refused and why.
        ->and($messages[1])->toBe('The driver reported SQLSTATE 23000, driver error 1062.');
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

it('drops the account, the tables and the seeded rows when seeding fails', function (): void {
    expect(fn (): Tenant => creationWith(defaults: failingSeeder())->create('Unseeded Practice', 'unseeded'))
        ->toThrow(TenantCreationFailed::class, 'at the [seeding] step');

    $tenant = Tenant::query()->sole();

    expect($tenant->getAttribute('state'))->toBe(TenantState::Suspended)
        ->and($this->databaseExists($this->expectedDatabase()))->toBeTrue()
        // The tables the migrations created are gone, and with them any role row
        // a half-finished seeding had committed: that is what keeps rule 18 true
        // when the thing that failed is the audit write (task T5).
        ->and($this->tablesIn($this->expectedDatabase()))->toBe([])
        ->and($this->accountExists($this->expectedAccount()))->toBeFalse()
        ->and(lastAuditEntry()?->getAttribute('context'))->toBe([
            'step' => TenantCreationStep::Seeding->value,
            'subdomain' => 'unseeded',
            'database' => $this->expectedDatabase(),
            'db_username' => $this->expectedAccount(),
            // The migrations ran before this step, so there were tables to drop
            // as well as an account. It says what it removed, never what it
            // meant to.
            'cleaned' => ['tables', 'account'],
        ]);
});

it('fails the creation when a seeded role cannot be audited', function (): void {
    // Rule 18, the other direction: the role rows commit before the entries are
    // written, so an audit write that fails has to take the whole creation with
    // it. The rows go with the tables the rollback drops, so no un-audited role
    // row survives.
    $audit = new T6RefusingAudit(app(WritesAudit::class), SeedTenantDefaults::AUDIT_ACTION_ROLE_CREATED);

    expect(fn (): Tenant => creationWith(audit: $audit)->create('Unaudited Practice', 'unaudited'))
        ->toThrow(TenantCreationFailed::class, 'at the [seeding] step');

    $tenant = Tenant::query()->sole();

    expect($tenant->getAttribute('state'))->toBe(TenantState::Suspended)
        ->and($this->tablesIn($this->expectedDatabase()))->toBe([])
        ->and($this->accountExists($this->expectedAccount()))->toBeFalse()
        // After this test's own baseline: the audit log is append-only, so the
        // seeding entries of every earlier test in the process are still in the
        // table (task P2-T0d).
        ->and(AuditEntry::query()
            ->where('id', '>', $this->landlordAuditBaseline)
            ->where('action', SeedTenantDefaults::AUDIT_ACTION_ROLE_CREATED)
            ->count())
        ->toBe(0);
});

it('carries nothing from the driver out of a step that failed in the database', function (): void {
    // Task T12b, the other half: a step after the insert can fail with a
    // QueryException of its own — from a tenant migration, or from the audit
    // write inside the activation transaction — and that one carries the
    // statement it was running as well as the connection it was running on.
    $migrations = new T6QueryFailingTenantMigrations(app(Migrator::class), app(), app(TenantWriteGate::class));

    $caught = null;

    try {
        creationWith(migrations: $migrations)->create('Query Failed Practice', 'query-failed');
    } catch (TenantCreationFailed $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(TenantCreationFailed::class)
        ->and($caught?->step)->toBe(TenantCreationStep::Migrations);

    $messages = creationFailureChain($caught);
    $chain = implode("\n", $messages);

    expect($messages)->toHaveCount(2)
        ->and($chain)->not->toContain(T6QueryFailingTenantMigrations::BINDING)
        ->and($chain)->not->toContain('no_such_column')
        ->and($chain)->not->toContain('select')
        ->and($chain)->not->toContain('Connection:')
        ->and($chain)->not->toContain((string) config('database.connections.'.LandlordMigrations::CONNECTION.'.database'))
        ->and($messages[1])->toContain('The driver reported');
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
        // The migrator's table and the tenant schema task T4 ships: the
        // migrations ran, which is what "the tenant works" means here.
        ->and($this->tablesIn($this->expectedDatabase()))->toBe([
            'migrations',
            'role_assignments',
            'role_permissions',
            'roles',
        ])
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
        // it is the one that was refused. After this test's own baseline, for
        // the reason in the case above.
        ->and(AuditEntry::query()
            ->where('id', '>', $this->landlordAuditBaseline)
            ->where('action', CreateTenant::AUDIT_ACTION_FAILED)
            ->count())->toBe(0);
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
