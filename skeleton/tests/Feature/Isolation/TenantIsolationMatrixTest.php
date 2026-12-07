<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use Tests\Isolation\CreatesIsolatedTenants;
use Tests\Isolation\IsolationMatrix;
use Tests\Isolation\IsolationRegistry;
use Tests\Support\RefreshesLandlordDatabase;
use Tests\Support\RequiresRedis;

/*
 * The tenant-isolation matrix (Phase 1 deliverable 9, task T7).
 *
 * Two real tenants, built by the real creation path, and every registered
 * isolation case run against both of them. This file is what MASTERPLAN Phase 1
 * calls the "Tenant-isolation test suite used by all later phases", and it
 * serves two acceptance checks:
 *
 *  - "Creating two tenants gives two databases, two MySQL users, and each user
 *    is refused on the other's database."
 *  - "A request on tenant A's subdomain can never read tenant B's rows, cache
 *    entries, session, queued job data or files. Each has a test." Three of the
 *    five are proved here after task T8 — rows, cache entries and the session,
 *    the rows half also over HTTP in TenantIsolationHttpTest.php. The queued job
 *    data and the files are still declared unwired, with a witness, in
 *    TenantIsolationCoverageTest.php.
 *
 * One set of tenants per run, not per case: the cost of this file is in
 * provisioning tenants, and every case loops over the same two. Failures are
 * aggregated so one run names every broken surface.
 */

uses(RefreshesLandlordDatabase::class, CreatesIsolatedTenants::class, RequiresRedis::class);

beforeEach(function (): void {
    // Two of the three registered cases are the cache and the session, which are
    // Redis (task T8). A missing Redis fails here, with the sentence
    // Tests\Support\RequiresRedis prints, and is never skipped.
    $this->requireRedis();

    $this->createIsolatedTenants();
});

afterEach(function (): void {
    $this->cleanUpIsolatedTenants();
});

it('keeps every registered surface to its own tenant', function (): void {
    $failures = IsolationMatrix::run($this->isolationTenants, IsolationRegistry::cases());

    // Every failure in one message, rather than the first one as a diff: a
    // matrix that reported one broken surface at a time would hide the rest
    // behind whichever case happened to be registered first.
    if ($failures !== []) {
        $this->fail("Tenant isolation failed:\n - ".implode("\n - ", $failures));
    }

    expect($failures)->toBe([]);
});

it('builds two tenants with their own database and their own MySQL account', function (): void {
    [$tenantA, $tenantB] = $this->isolationTenants;

    $databaseA = (string) $tenantA->getAttribute('database');
    $databaseB = (string) $tenantB->getAttribute('database');

    expect($databaseA)->not->toBe($databaseB)
        ->and($tenantA->getAttribute('db_username'))->not->toBe($tenantB->getAttribute('db_username'))
        ->and($this->databaseExists($databaseA))->toBeTrue()
        ->and($this->databaseExists($databaseB))->toBeTrue();
});

it('names one tenant database as a decimal prefix of the other', function (): void {
    [$tenantA, $tenantB] = $this->isolationTenants;

    $idA = (string) $tenantA->getKey();
    $idB = (string) $tenantB->getKey();

    // The ids are N and N * 10, so tenant A's database name is a prefix of
    // tenant B's. The database argument of GRANT is a LIKE pattern, so a grant
    // one wildcard too wide — `ots\_t\_<N>%` instead of `ots\_t\_<N>\_testing` —
    // would cover tenant B's database as well. Two unrelated ids would not
    // notice that; these do, and the refusal test below is what notices.
    expect($idB)->not->toBe($idA)
        ->and(str_starts_with($idB, $idA))->toBeTrue()
        ->and(str_starts_with(
            (string) $tenantB->getAttribute('database'),
            rtrim((string) $tenantA->getAttribute('database'), '_testing'),
        ))->toBeTrue();
});

it('refuses every tenant account on every other tenant database, and lets each reach its own', function (): void {
    $tenants = $this->isolationTenants;

    // Every ordered pair, both directions, rather than one pair in one
    // direction (MASTERPLAN Phase 1 acceptance check 1, AGENTS.md rule 9).
    foreach ($tenants as $credentialsOf) {
        foreach ($tenants as $databaseOf) {
            if ($credentialsOf->getKey() === $databaseOf->getKey()) {
                continue;
            }

            $refusal = $this->refusalForCrossTenantLogin($credentialsOf, $databaseOf);

            // An empty string means the query succeeded, which is the isolation
            // break this check exists for.
            expect($refusal)->toContain('denied');
        }
    }

    // And every account does reach its own database, so a credential that works
    // nowhere — a typo, a dropped account, a password that never matched —
    // cannot pass the refusals above.
    foreach ($tenants as $tenant) {
        $tenant->makeCurrent();

        expect(DB::connection(TenantConnection::NAME)->getDatabaseName())
            ->toBe((string) $tenant->getAttribute('database'))
            ->and(DB::connection(TenantConnection::NAME)->select('select 1 as ok'))->not->toBeEmpty();
    }

    Tenant::forgetCurrent();
});
