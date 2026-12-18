<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Database\TenantDatabaseProvisioner;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Exceptions\SubdomainRefused;
use OpenTibbStack\Core\Exceptions\TenantCreationFailed;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use OpenTibbStack\Core\Tenancy\SeedTenantDefaults;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use Tests\Support\CreatesTenantsForReal;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * Creating a tenant, against the real MySQL server (Phase 1 deliverable 4,
 * task T6).
 *
 * The unit tests in the core package prove what the naming convention and the
 * refusals decide. This file proves the decision reaches MySQL: a database that
 * exists, an account that can reach it and nothing else, a schema inside it, a
 * row that is active only once all of that worked, and two audit entries saying
 * so.
 */

uses(RefreshesLandlordDatabase::class, CreatesTenantsForReal::class);

beforeEach(function (): void {
    $this->prepareRealTenantCreation();
});

afterEach(function (): void {
    $this->cleanUpRealTenants();
});

/**
 * The entries written since the landlord schema was rebuilt, oldest first.
 *
 * @return list<AuditEntry>
 */
function auditEntriesAfterBaseline(int $baseline): array
{
    return AuditEntry::query()
        ->where('id', '>', $baseline)
        ->orderBy('id')
        ->get()
        ->all();
}

it('creates the database, the account, the schema and an active tenant', function (): void {
    $tenant = app(CreateTenant::class)->create('Northside Family Practice', 'northside');

    $database = $this->expectedDatabase();
    $account = $this->expectedAccount();

    expect((int) $tenant->getKey())->toBe($this->nextTenantId)
        ->and($tenant->getAttribute('subdomain'))->toBe('northside')
        ->and($tenant->getAttribute('database'))->toBe($database)
        ->and($tenant->getAttribute('db_username'))->toBe($account)
        ->and($tenant->getAttribute('state'))->toBe(TenantState::Active)
        ->and($this->databaseExists($database))->toBeTrue()
        // The migrator's own repository and the tenant schema the migrations
        // built — the three role tables of task T4, which are every tenant
        // migration there is. That the tables are here at all is the proof that
        // the new account can write to its own database.
        ->and($this->tablesIn($database))->toBe([
            'migrations',
            'role_assignments',
            'role_permissions',
            'roles',
        ]);
});

it('normalises the subdomain before it checks or stores it', function (): void {
    $tenant = app(CreateTenant::class)->create('Padded Practice', '  SouthSide  ');

    expect($tenant->getAttribute('subdomain'))->toBe('southside');
});

it('refuses a reserved subdomain before anything is created', function (): void {
    expect(fn (): Tenant => app(CreateTenant::class)->create('Reserved Practice', 'admin'))
        ->toThrow(SubdomainRefused::class)
        ->and(Tenant::query()->count())->toBe(0)
        ->and($this->databaseExists($this->expectedDatabase()))->toBeFalse();
});

it('refuses a malformed subdomain before anything is created', function (string $subdomain): void {
    expect(fn (): Tenant => app(CreateTenant::class)->create('Malformed Practice', $subdomain))
        ->toThrow(SubdomainRefused::class)
        ->and(Tenant::query()->count())->toBe(0);
})->with(['demo--clinic', 'xn--brkenpraxis', '-leading', 'with.dot', str_repeat('a', 64)]);

it('stores the database password encrypted, readable only through the cast', function (): void {
    $tenant = app(CreateTenant::class)->create('Encrypted Practice', 'encrypted');

    $stored = (string) DB::table('tenants')->where('id', $tenant->getKey())->value('db_password');
    $password = (string) $tenant->getAttribute('db_password');

    expect($password)->toMatch('/\A[0-9a-f]{64}\z/')
        ->and($stored)->not->toBe($password)
        ->and($stored)->not->toContain($password)
        // The cast keeps it out of every serialised form of the model.
        ->and($tenant->toArray())->not->toHaveKey('db_password');
});

it('gives the tenant account its privileges on its own database and nowhere else', function (): void {
    $tenant = app(CreateTenant::class)->create('Granted Practice', 'granted');

    $tenant->makeCurrent();

    // Quoting of the account differs between MySQL versions, so the comparison
    // is on the parts that are the grant rather than on the whole line.
    $grants = array_map(
        static fn (string $grant): string => str_replace(['`', "'"], '', $grant),
        $this->grantsForCurrentTenant(),
    );

    $database = $this->expectedDatabase();
    $account = $this->expectedAccount();

    // Two grants and no more: a bare USAGE on everything, which is what MySQL
    // writes for an account that exists and reaches nothing, and one grant on
    // this tenant's own database.
    expect($grants)->toHaveCount(2);

    $global = array_values(array_filter($grants, static fn (string $g): bool => str_contains($g, 'ON *.*')));
    $own = array_values(array_filter($grants, static fn (string $g): bool => ! str_contains($g, 'ON *.*')));

    expect($global)->toHaveCount(1)
        ->and($global[0])->toContain('GRANT USAGE ON *.*')
        ->and($own)->toHaveCount(1)
        // On the escaped pattern of this one database, to this one account.
        ->and($own[0])->toContain(str_replace('_', '\_', $database).'.*')
        ->and($own[0])->toContain('TO '.$account.'@%');

    // Exactly the privileges the provisioner lists, as a set: MySQL reports
    // them in its own order, which is not the order they were granted in.
    $granted = explode(', ', (string) preg_replace('/\AGRANT (.*) ON .*\z/', '$1', $own[0]));

    sort($granted);
    $expected = TenantDatabaseProvisioner::TENANT_PRIVILEGES;
    sort($expected);

    expect($granted)->toBe($expected);

    // And nothing else anywhere.
    foreach ($grants as $grant) {
        expect($grant)->not->toContain('WITH GRANT OPTION')
            ->and($grant)->not->toContain('CREATE USER')
            ->and($grant)->not->toContain('ALL PRIVILEGES');
    }
});

it('refuses each tenant account on the other tenant database', function (): void {
    $create = app(CreateTenant::class);

    $tenantA = $create->create('Practice A', 'practice-a');
    $tenantB = $create->create('Practice B', 'practice-b');

    expect($tenantA->getAttribute('database'))->not->toBe($tenantB->getAttribute('database'))
        ->and($tenantA->getAttribute('db_username'))->not->toBe($tenantB->getAttribute('db_username'));

    // Each account, against the other's database. An empty string here would
    // mean the query succeeded, which is the isolation break this check exists
    // for (MASTERPLAN Phase 1 acceptance check 1, AGENTS.md rule 9).
    expect($this->refusalForCrossTenantLogin($tenantA, $tenantB))->toContain('denied')
        ->and($this->refusalForCrossTenantLogin($tenantB, $tenantA))->toContain('denied');

    // And each one does reach its own, so the refusals above are about the
    // grant and not about a credential that works nowhere.
    $tenantA->makeCurrent();
    expect(DB::connection(TenantConnection::NAME)->getDatabaseName())
        ->toBe($tenantA->getAttribute('database'))
        ->and(DB::connection(TenantConnection::NAME)->select('select 1 as ok'))->not->toBeEmpty();

    $tenantB->makeCurrent();
    expect(DB::connection(TenantConnection::NAME)->select('select 1 as ok'))->not->toBeEmpty();
});

it('audits the start, the three seeded roles and the completion, in that order', function (): void {
    $tenant = app(CreateTenant::class)->create('Audited Practice', 'audited');

    $entries = auditEntriesAfterBaseline($this->landlordAuditBaseline);

    // Five, and only five: the two this class writes, and one per role that
    // step 7 seeded (task T5). A sixth would mean a step audited something
    // nobody reviewed.
    expect($entries)->toHaveCount(5)
        ->and(array_map(
            static fn (AuditEntry $entry): string => (string) $entry->getAttribute('action'),
            $entries,
        ))->toBe([
            CreateTenant::AUDIT_ACTION_STARTED,
            SeedTenantDefaults::AUDIT_ACTION_ROLE_CREATED,
            SeedTenantDefaults::AUDIT_ACTION_ROLE_CREATED,
            SeedTenantDefaults::AUDIT_ACTION_ROLE_CREATED,
            CreateTenant::AUDIT_ACTION_CREATED,
        ]);

    $started = $entries[0];
    $created = $entries[4];

    // The seeded roles are audited as roles, by role id, and never as the
    // tenant: what was created there is a role row (task T5).
    foreach (array_slice($entries, 1, 3) as $seeded) {
        expect($seeded->getAttribute('subject_type'))->toBe(SeedTenantDefaults::AUDIT_SUBJECT)
            ->and($seeded->getAttribute('tenant_id'))->toBe((int) $tenant->getKey())
            ->and($seeded->getAttribute('subject_id'))->not->toBe((string) $tenant->getKey());
    }

    foreach ([$started, $created] as $entry) {
        expect($entry->getAttribute('subject_type'))->toBe(CreateTenant::AUDIT_SUBJECT)
            ->and($entry->getAttribute('subject_id'))->toBe((string) $tenant->getKey())
            ->and($entry->getAttribute('tenant_id'))->toBe((int) $tenant->getKey());

        $context = $entry->getAttribute('context');

        expect($context)->toBe([
            'subdomain' => 'audited',
            'database' => $this->expectedDatabase(),
            'db_username' => $this->expectedAccount(),
        ]);
    }
});

it('never writes the practice name or the password into an audit entry', function (): void {
    $name = 'Doctor Mahlangu Family Practice';

    $tenant = app(CreateTenant::class)->create($name, 'confidential');

    $password = (string) $tenant->getAttribute('db_password');

    foreach (auditEntriesAfterBaseline($this->landlordAuditBaseline) as $entry) {
        $encoded = (string) json_encode([
            $entry->getAttribute('context'),
            $entry->getAttribute('reason'),
            $entry->getAttribute('actor_label'),
        ]);

        // decision 0015: the practice name is treated as encrypted data and
        // never reaches an audit context. AGENTS.md rule 12: nor does a
        // credential.
        expect($encoded)->not->toContain($name)
            ->and($encoded)->not->toContain('Mahlangu')
            ->and($encoded)->not->toContain($password);
    }
});

it('leaves no tenant current', function (): void {
    app(CreateTenant::class)->create('Forgetful Practice', 'forgetful');

    expect(Tenant::current())->toBeNull();
});

it('refuses a subdomain that is already taken, without touching MySQL', function (): void {
    app(CreateTenant::class)->create('First Practice', 'taken');

    $databaseOfSecond = $this->expectedDatabase($this->nextTenantId + 1);

    expect(fn (): Tenant => app(CreateTenant::class)->create('Second Practice', 'taken'))
        ->toThrow(TenantCreationFailed::class, 'already taken')
        ->and(Tenant::query()->count())->toBe(1)
        ->and($this->databaseExists($databaseOfSecond))->toBeFalse();
});
