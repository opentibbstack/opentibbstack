<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use OpenTibbStack\Core\Access\PublicRoute;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Exceptions\TenantLookupUnavailable;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\CentralHosts;
use OpenTibbStack\Core\Tenancy\RequireTenant;
use OpenTibbStack\Core\Tenancy\SubdomainTenantFinder;
use Pdo\Mysql;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * Tenant resolution by subdomain, over real requests (Phase 1 deliverable 2,
 * task T5).
 *
 * The tests here go through the HTTP stack rather than calling the finder,
 * because what T5 promises is a property of a request: this host reaches this
 * tenant, every other host reaches the neutral page, and the landlord database
 * is asked once.
 *
 * The probe routes are registered in the test rather than shipped in
 * routes/web.php. Every route has to declare the permission it needs
 * (AGENTS.md rule 15) and permissions arrive in Phase 2, so T5 ships no tenant
 * route of its own.
 */

uses(RefreshesLandlordDatabase::class);

/**
 * Three tenants, one per state that matters here: resolution must not care.
 *
 * Saved the way the creation command (task T6) will: the identifiers and the
 * state are assigned explicitly, because they are not mass assignable.
 */
function t5Tenant(string $subdomain, TenantState $state = TenantState::Active): Tenant
{
    $tenant = new Tenant;

    $tenant->forceFill([
        'name' => 'Practice '.$subdomain,
        'subdomain' => $subdomain,
        'database' => 'ots_tenant_'.str_replace('-', '_', $subdomain),
        'db_username' => 'ots_t_'.str_replace('-', '_', $subdomain),
        'db_password' => 'tenant-db-password-'.$subdomain,
        'state' => $state,
    ]);

    $tenant->save();

    return $tenant;
}

/**
 * Reconfigure the central host list for one test (Phase 2 task T8).
 *
 * The list is read once, by the singleton binding, so the resolved instance has
 * to be given up for the next request to see the new value. Nothing else is
 * touched: the gate resolves the middleware from the container per request.
 */
function t8CentralHosts(string $hosts): void
{
    config([CentralHosts::CONFIG_KEY => $hosts]);

    app()->forgetInstance(CentralHosts::class);
}

/**
 * Every query this request made against the landlord `tenants` table.
 *
 * @return list<string>
 */
function t5TenantQueries(Closure $during): array
{
    $queries = [];

    DB::listen(static function (QueryExecuted $query) use (&$queries): void {
        if (str_contains($query->sql, 'tenants')) {
            $queries[] = $query->sql;
        }
    });

    $during();

    return $queries;
}

beforeEach(function (): void {
    // ots.public beside ots.tenant on every probe since Phase 2 task T7: every
    // route declares exactly one access rule, and these need a tenant and no
    // permission.
    Route::middleware([PublicRoute::ALIAS, RequireTenant::ALIAS])->get('/t5/tenant', static fn (): string => Tenant::current()?->subdomain ?? 'none');

    // What the current tenant's state is *while the request is being served*.
    // Since task T9 the tenant is forgotten when the request ends, so a test
    // that asked Tenant::current() afterwards would be asking nothing: null
    // satisfies "not active" without having resolved anything at all.
    Route::middleware([PublicRoute::ALIAS, RequireTenant::ALIAS])->get('/t5/tenant-state', static fn (): string => Tenant::current()?->state->value ?? 'none');

    Route::middleware(PublicRoute::ALIAS)->get('/t5/open', static fn (): string => 'open');

    t5Tenant('demo');
    t5Tenant('clinic-two');
    t5Tenant('paused', TenantState::Suspended);
    t5Tenant('gone', TenantState::Exited);
});

it('resolves the tenant named by the subdomain', function (): void {
    // The route answers with the subdomain of whichever tenant was current while
    // it ran, so the body is the assertion about resolution. Since task T9 the
    // tenant is given up when the request ends, which the second expectation
    // states: before T9 this file asserted the tenant was still current
    // afterwards, which was the stale-tenant defect asserted in passing.
    $this->get('http://demo.ots.test/t5/tenant')
        ->assertOk()
        ->assertSee('demo');

    expect(Tenant::checkCurrent())->toBeFalse();
});

it('resolves each tenant to its own row and never to another', function (string $subdomain): void {
    $response = $this->get("http://{$subdomain}.ots.test/t5/tenant");

    $response->assertOk()
        ->assertSee($subdomain)
        ->assertDontSee('none');

    // Exactly the one it was asked for: the body is the subdomain and nothing
    // else, so another tenant's row cannot have answered.
    expect(trim($response->getContent() === false ? '' : $response->getContent()))->toBe($subdomain)
        ->and(Tenant::checkCurrent())->toBeFalse();
})->with(['demo', 'clinic-two']);

it('resolves a tenant whatever its state', function (string $subdomain, TenantState $state): void {
    // T5 resolves; T10 decides what a state permits. A finder that returned
    // null for a suspended tenant would answer "this practice does not exist"
    // instead of the notice page decision 0008 requires, so the finder is asked
    // directly here — task T10 made the middleware refuse both of these states,
    // so a request can no longer be the thing that proves resolution.
    $request = Request::create("http://{$subdomain}.ots.test/t5/tenant-state");

    $resolved = app(SubdomainTenantFinder::class)->findForRequest($request);

    expect($resolved)->toBeInstanceOf(Tenant::class)
        ->and($resolved?->subdomain)->toBe($subdomain)
        ->and($resolved?->state)->toBe($state)
        ->and($state)->not->toBe(TenantState::Active)
        ->and(Tenant::checkCurrent())->toBeFalse();
})->with([
    'suspended' => ['paused', TenantState::Suspended],
    'exited' => ['gone', TenantState::Exited],
]);

it('refuses a request to a tenant whose state serves none, and serves a read-only one', function (): void {
    // The request half of task T10, stated here as well because this file is
    // where the host rule is pinned: the states that serve no request are
    // refused by the same global gate that refuses an unknown host, before
    // routing and before any session. tests/Feature/TenantStateMatrixTest.php
    // carries the whole matrix and the body of each page.
    $this->get('http://paused.ots.test/t5/tenant-state')->assertStatus(503);
    $this->get('http://gone.ots.test/t5/tenant-state')->assertNotFound();

    t5Tenant('slowed', TenantState::ReadOnly);

    $this->get('http://slowed.ots.test/t5/tenant-state')
        ->assertOk()
        ->assertSee(TenantState::ReadOnly->value);

    expect(Tenant::checkCurrent())->toBeFalse();
});

it('lowercases the host before it splits the label off', function (): void {
    $this->get('http://DEMO.OTS.TEST/t5/tenant')->assertOk()->assertSee('demo');
});

it('ignores a trailing dot and a port on the host', function (string $host): void {
    $this->get("http://{$host}/t5/tenant")->assertOk()->assertSee('demo');
})->with([
    'fqdn' => 'demo.ots.test.',
    'port' => 'demo.ots.test:8080',
]);

it('serves the central routes on the central host, with no tenant', function (): void {
    $this->get('http://ots.test/t5/open')->assertOk()->assertSee('open');

    expect(Tenant::checkCurrent())->toBeFalse();
});

it('keeps the application root on the central host', function (): void {
    // ExampleTest covers this through a relative URI, which resolves against
    // APP_URL. This states the same thing with the host spelled out.
    $this->get('http://ots.test/')->assertOk();
});

it('refuses a tenant-only route on the central host', function (): void {
    $this->get('http://ots.test/t5/tenant')->assertNotFound();

    expect(Tenant::checkCurrent())->toBeFalse();
});

it('serves the central routes on a second central host too', function (): void {
    // Phase 2 task T8. The sign-in host of deliverable 3 and the patient portal
    // of Phase 9 are central hosts, so the gate reads a list, and every entry
    // behaves exactly as the single host did.
    t8CentralHosts('ots.test,auth.ots.test');

    $this->get('http://auth.ots.test/t5/open')->assertOk()->assertSee('open');

    expect(Tenant::checkCurrent())->toBeFalse();
});

it('refuses a tenant-only route on a second central host, identically', function (): void {
    // Byte for byte the page the first central host gets: a second central host
    // is not a second kind of answer (NeutralNotFound).
    t8CentralHosts('ots.test,auth.ots.test');

    $onTheDomain = $this->get('http://ots.test/t5/tenant');
    $onTheSignInHost = $this->get('http://auth.ots.test/t5/tenant');

    $onTheDomain->assertNotFound();
    $onTheSignInHost->assertNotFound();

    expect($onTheSignInHost->getContent())->toBe($onTheDomain->getContent())
        ->and(Tenant::checkCurrent())->toBeFalse();
});

it('keeps resolving tenants while a second central host is configured', function (): void {
    // The two branches do not interfere: a listed host is answered before the
    // finder is reached, and every other host is resolved exactly as before.
    t8CentralHosts('ots.test,auth.ots.test');

    $this->get('http://demo.ots.test/t5/tenant')->assertOk()->assertSee('demo');
    $this->get('http://www.ots.test/t5/open')->assertNotFound();
    $this->get('http://nosuch.ots.test/t5/open')->assertNotFound();

    expect(Tenant::checkCurrent())->toBeFalse();
});

it('forgets a tenant on a second central host, as on the first', function (): void {
    // The task T9 defect, per host: a central request holds no tenant, so in a
    // process that has already served a tenant request it has to *hold none*
    // rather than merely fail to set one.
    t8CentralHosts('ots.test,auth.ots.test');

    $this->get('http://demo.ots.test/t5/tenant')->assertOk()->assertSee('demo');
    $this->get('http://auth.ots.test/t5/tenant')->assertNotFound();

    expect(Tenant::checkCurrent())->toBeFalse();
});

it('does not serve a host that was never listed', function (): void {
    // `my.ots.test` is reserved, so it is a host a central list may hold — but
    // not one it holds unless it was configured.
    t8CentralHosts('ots.test,auth.ots.test');

    $this->get('http://my.ots.test/t5/open')->assertNotFound();

    expect(Tenant::checkCurrent())->toBeFalse();
});

it('gives the neutral page to every host that holds no tenant', function (string $host): void {
    $this->get("http://{$host}/t5/open")->assertNotFound();

    expect(Tenant::checkCurrent())->toBeFalse();
})->with([
    'unknown subdomain' => 'nosuch.ots.test',
    'reserved subdomain' => 'www.ots.test',
    'reserved api host' => 'api.ots.test',
    'hyphen at the edge' => '-demo.ots.test',
    'punycode label' => 'xn--80ak6aa92e.ots.test',
    'consecutive hyphens' => 'demo--two.ots.test',
    'two labels below the domain' => 'a.b.ots.test',
    'central domain as a prefix' => 'demo.ots.test.evil.test',
    'suffix without a dot boundary' => 'xots.test',
    'outside the central domain' => 'demo.evil.test',
    'unrelated host' => 'localhost',
    'ip address' => '127.0.0.1',
]);

it('gives the neutral page on the application root too, not only on tenant routes', function (string $host): void {
    // The host rule is one rule for every route: an unknown or reserved host
    // never reaches the central application.
    $this->get("http://{$host}/")->assertNotFound();
})->with([
    'valid but unknown subdomain' => 'nosuch.ots.test',
    'reserved subdomain' => 'www.ots.test',
]);

it('answers the health endpoint on any host', function (string $host): void {
    // The one exemption. A load balancer and a deployment script call it
    // before DNS, the central domain setting or the tenants table are
    // necessarily right.
    $this->get("http://{$host}/up")->assertOk();
})->with([
    'the central host' => 'ots.test',
    'a tenant host' => 'demo.ots.test',
    'an unknown subdomain' => 'nosuch.ots.test',
    'a reserved subdomain' => 'www.ots.test',
    'a host outside the central domain' => 'evil.test',
]);

it('exempts the health path exactly, not anything beginning with it', function (): void {
    $this->get('http://nosuch.ots.test/up/x')->assertNotFound();
    $this->get('http://nosuch.ots.test/upload')->assertNotFound();
});

it('does not let a forwarded host select a tenant', function (array $headers): void {
    // Tenant resolution reads the Host header and never a forwarded one: which
    // proxies are trusted is a per-deployment middleware setting, and it must
    // not be able to change which tenant's records a request reaches
    // (AGENTS.md rule 17).
    $this->get('http://ots.test/t5/tenant', $headers)->assertNotFound();

    expect(Tenant::checkCurrent())->toBeFalse();
})->with([
    'x-forwarded-host' => [['X-Forwarded-Host' => 'demo.ots.test']],
    'x-forwarded-server' => [['X-Forwarded-Server' => 'demo.ots.test']],
    'x-original-host' => [['X-Original-Host' => 'demo.ots.test']],
    'x-host' => [['X-Host' => 'demo.ots.test']],
    'forwarded' => [['Forwarded' => 'host=demo.ots.test']],
]);

it('does not let a host that only looks like a tenant select one', function (): void {
    $this->get('http://demo.ots.test.evil.test/t5/tenant')->assertNotFound();

    expect(Tenant::checkCurrent())->toBeFalse();
});

it('asks the landlord database once for a tenant it finds', function (): void {
    $queries = t5TenantQueries(fn () => $this->get('http://demo.ots.test/t5/tenant')->assertOk());

    expect($queries)->toHaveCount(1);
});

it('asks the landlord database once for a subdomain it does not find', function (): void {
    $queries = t5TenantQueries(fn () => $this->get('http://nosuch.ots.test/t5/open')->assertNotFound());

    expect($queries)->toHaveCount(1);
});

it('asks the landlord database not at all for a label it can refuse', function (): void {
    // A reserved or malformed label never reaches a query: the checker refuses
    // it first.
    $queries = t5TenantQueries(fn () => $this->get('http://www.ots.test/t5/open')->assertNotFound());

    expect($queries)->toBeEmpty();
});

it('looks a subdomain up once per request, even when the first look found nothing', function (): void {
    // In production spatie resolves the tenant while the providers boot and the
    // middleware reuses that answer. The boot pass is skipped for console
    // processes, including this test runner, so the memo is exercised directly:
    // two calls with the same request, one query.
    $finder = app(SubdomainTenantFinder::class);
    $request = Request::create('http://nosuch.ots.test/');

    $queries = t5TenantQueries(static function () use ($finder, $request): void {
        expect($finder->findForRequest($request))->toBeNull()
            ->and($finder->findForRequest($request))->toBeNull();
    });

    expect($queries)->toHaveCount(1);
});

it('memoises a tenant it found on the request, not on itself', function (): void {
    $finder = app(SubdomainTenantFinder::class);
    $first = Request::create('http://demo.ots.test/');
    $second = Request::create('http://clinic-two.ots.test/');

    expect($finder->findForRequest($first)?->subdomain)->toBe('demo')
        ->and($finder->findForRequest($second)?->subdomain)->toBe('clinic-two')
        ->and($finder->findForRequest($first)?->subdomain)->toBe('demo');

    $queries = t5TenantQueries(static function () use ($finder, $first): void {
        $finder->findForRequest($first);
    });

    expect($queries)->toBeEmpty();
});

it('fails closed, and not as a not-found, when the landlord database is unreachable', function (): void {
    $notFound = $this->get('http://nosuch.ots.test/t5/open');
    $notFound->assertNotFound();

    // A closed port on the loopback address refuses the connection at once, and
    // the short timeout caps the wait if anything is listening after all, so a
    // dead landlord cannot stall the suite.
    config([
        'database.connections.'.LandlordMigrations::CONNECTION.'.host' => '127.0.0.1',
        'database.connections.'.LandlordMigrations::CONNECTION.'.port' => 1,
        'database.connections.'.LandlordMigrations::CONNECTION.'.options' => [
            PDO::ATTR_TIMEOUT => 1,
            Mysql::ATTR_MULTI_STATEMENTS => false,
        ],
    ]);

    DB::purge(LandlordMigrations::CONNECTION);

    try {
        $response = $this->get('http://demo.ots.test/t5/tenant');

        $response->assertStatus(503);

        expect($response->headers->get('Retry-After'))->toBe('60')
            ->and($response->getContent())->not->toBe($notFound->getContent());
    } finally {
        DB::purge(LandlordMigrations::CONNECTION);
    }
});

it('says nothing about the host in the outage it reports', function (): void {
    // The message reaches the log on every request for as long as the outage
    // lasts, and a Host header is untrusted input (AGENTS.md rule 11).
    $message = TenantLookupUnavailable::whileResolvingSubdomain()->getMessage();

    expect($message)->not->toContain('ots.test')
        ->and($message)->not->toContain('demo');
});

it('carries nothing from the driver out of an unreachable lookup', function (): void {
    // Task T12b. The message was already clean; the chain under it was not.
    // Whichever exception the driver throws here — a QueryException whose one
    // binding is the subdomain, or the connector's bare PDOException — it names
    // the host, the port, the database and the account it tried.
    config([
        'database.connections.'.LandlordMigrations::CONNECTION.'.host' => '127.0.0.1',
        'database.connections.'.LandlordMigrations::CONNECTION.'.port' => 1,
        'database.connections.'.LandlordMigrations::CONNECTION.'.options' => [
            PDO::ATTR_TIMEOUT => 1,
            Mysql::ATTR_MULTI_STATEMENTS => false,
        ],
    ]);

    DB::purge(LandlordMigrations::CONNECTION);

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
