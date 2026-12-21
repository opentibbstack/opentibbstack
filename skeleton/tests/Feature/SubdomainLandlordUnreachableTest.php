<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use OpenTibbStack\Core\Access\PublicRoute;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Exceptions\TenantLookupUnavailable;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\RequireTenant;
use OpenTibbStack\Core\Tenancy\SubdomainTenantFinder;
use Pdo\Mysql;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * What a request gets when the landlord database cannot be reached (Phase 1
 * task T5, task T12b).
 *
 * These two cases lived in tests/Feature/SubdomainResolutionTest.php until task
 * P2-T0d. They are the only two in that file that call `DB::purge()`, and a
 * purge throws the open transaction away with the PDO, so one file holding them
 * held every one of its 51 tests on the full landlord refresh — about 30 seconds
 * of a 371-second run for a rebuild that 49 of them could not observe. Split out,
 * the resolution file cleans up per test and these two keep the refresh they
 * need.
 *
 * Nothing else changed: both cases are the ones that were there, assertions
 * included.
 */

uses(RefreshesLandlordDatabase::class);

/**
 * One active tenant to resolve, saved the way the creation command saves one.
 *
 * Named apart from `t5Tenant()` in the resolution file on purpose: Pest loads
 * every test file into one process, so two files cannot declare the same
 * function.
 */
function t5uTenant(string $subdomain): Tenant
{
    $tenant = new Tenant;

    $tenant->forceFill([
        'name' => 'Practice '.$subdomain,
        'subdomain' => $subdomain,
        'database' => 'ots_tenant_'.str_replace('-', '_', $subdomain),
        'db_username' => 'ots_t_'.str_replace('-', '_', $subdomain),
        'db_password' => 'tenant-db-password-'.$subdomain,
        'state' => TenantState::Active,
    ]);

    $tenant->save();

    return $tenant;
}

/**
 * Point the landlord connection at a closed port.
 *
 * A closed port on the loopback address refuses the connection at once, and the
 * short timeout caps the wait if anything is listening after all, so a dead
 * landlord cannot stall the suite.
 */
function t5uBreakLandlord(): void
{
    config([
        'database.connections.'.LandlordMigrations::CONNECTION.'.host' => '127.0.0.1',
        'database.connections.'.LandlordMigrations::CONNECTION.'.port' => 1,
        'database.connections.'.LandlordMigrations::CONNECTION.'.options' => [
            PDO::ATTR_TIMEOUT => 1,
            Mysql::ATTR_MULTI_STATEMENTS => false,
        ],
    ]);

    DB::purge(LandlordMigrations::CONNECTION);
}

beforeEach(function (): void {
    // The same two probes the resolution file registers, for the same reason:
    // every route declares exactly one access rule (AGENTS.md rule 15), and
    // these need a tenant and no permission.
    Route::middleware([PublicRoute::ALIAS, RequireTenant::ALIAS])->get('/t5/tenant', static fn (): string => Tenant::current()?->subdomain ?? 'none');

    Route::middleware(PublicRoute::ALIAS)->get('/t5/open', static fn (): string => 'open');

    t5uTenant('demo');
});

it('fails closed, and not as a not-found, when the landlord database is unreachable', function (): void {
    $notFound = $this->get('http://nosuch.ots.test/t5/open');
    $notFound->assertNotFound();

    t5uBreakLandlord();

    try {
        $response = $this->get('http://demo.ots.test/t5/tenant');

        $response->assertStatus(503);

        expect($response->headers->get('Retry-After'))->toBe('60')
            ->and($response->getContent())->not->toBe($notFound->getContent());
    } finally {
        DB::purge(LandlordMigrations::CONNECTION);
    }
});

it('carries nothing from the driver out of an unreachable lookup', function (): void {
    // Task T12b. The message was already clean; the chain under it was not.
    // Whichever exception the driver throws here — a QueryException whose one
    // binding is the subdomain, or the connector's bare PDOException — it names
    // the host, the port, the database and the account it tried.
    t5uBreakLandlord();

    Log::spy();

    $caught = null;

    try {
        app(SubdomainTenantFinder::class)->findForRequest(Request::create('http://demo.ots.test/'));
    } catch (TenantLookupUnavailable $exception) {
        $caught = $exception;
    } finally {
        DB::purge(LandlordMigrations::CONNECTION);
    }

    expect($caught)->toBeInstanceOf(TenantLookupUnavailable::class);

    // Every message in the chain, not only the top one.
    $messages = [];

    for ($link = $caught; $link !== null; $link = $link->getPrevious()) {
        $messages[] = $link->getMessage();
    }

    $chain = implode("\n", $messages);

    expect($messages)->toHaveCount(2)
        ->and($chain)->not->toContain('demo')
        ->and($chain)->not->toContain('ots.test')
        ->and($chain)->not->toContain('127.0.0.1')
        ->and($chain)->not->toContain((string) config('database.connections.'.LandlordMigrations::CONNECTION.'.database'))
        ->and($chain)->not->toContain((string) config('database.connections.'.LandlordMigrations::CONNECTION.'.username'))
        // What is left is the pair an operator diagnoses an outage with.
        ->and($messages[1])->toContain('The driver reported');

    // And nothing else reached the log on the way: this path reports through the
    // handler, which the HTTP test above exercises, so the only entries a bare
    // finder call can produce are its own.
    Log::shouldNotHaveReceived('error');
});
