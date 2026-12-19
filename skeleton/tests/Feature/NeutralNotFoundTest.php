<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use OpenTibbStack\Core\Access\PublicRoute;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\RequireTenant;
use Tests\Support\RollsBackLandlordRows;

/*
 * The neutral not-found page (Phase 1 deliverable 2, task T5).
 *
 * One response for every cause. The point is not tidiness: an answer that
 * differs by cause lets a stranger tell "no such practice" from "that name is
 * reserved" from "that practice exists but you are on the wrong host", and from
 * those three a platform's practice list can be enumerated.
 */

uses(RollsBackLandlordRows::class);

/**
 * Every host that must produce the same bytes, one per cause.
 *
 * @return array<string, string>
 */
function neutralCauses(): array
{
    return [
        'unknown subdomain' => 'nosuch.ots.test',
        'reserved subdomain' => 'www.ots.test',
        'malformed subdomain' => '-demo.ots.test',
        'punycode subdomain' => 'xn--80ak6aa92e.ots.test',
        'two labels below the domain' => 'a.b.ots.test',
        'outside the central domain' => 'demo.evil.test',
        'unrelated host' => 'localhost',
    ];
}

/**
 * The headers that are compared, which is all of them except the clock.
 *
 * @param  array<string, list<string|null>>  $headers
 * @return array<string, list<string|null>>
 */
function neutralHeaders(array $headers): array
{
    unset($headers['date']);

    ksort($headers);

    return $headers;
}

beforeEach(function (): void {
    // ots.public beside ots.tenant since Phase 2 task T7: every route declares
    // exactly one access rule, and this probe needs a tenant and no permission.
    Route::middleware([PublicRoute::ALIAS, RequireTenant::ALIAS])->get('/t5/tenant', static fn (): string => 'tenant');

    $tenant = new Tenant;

    $tenant->forceFill([
        'name' => 'Demo Practice',
        'subdomain' => 'demo',
        'database' => 'ots_tenant_demo',
        'db_username' => 'ots_t_demo',
        'db_password' => 'tenant-db-password-demo',
        'state' => TenantState::Active,
    ]);

    $tenant->save();
});

it('answers every cause with the same bytes', function (): void {
    $responses = array_map(
        fn (string $host) => $this->get("http://{$host}/"),
        neutralCauses(),
    );

    // A tenant-only route refused on the central host is the eighth cause: it
    // comes through RequireTenant rather than the host gate, and it must not be
    // distinguishable from the other seven.
    $responses['tenant route on the central host'] = $this->get('http://ots.test/t5/tenant');

    $first = array_shift($responses);
    $first->assertNotFound();

    foreach ($responses as $cause => $response) {
        expect($response->getStatusCode())->toBe($first->getStatusCode(), $cause)
            ->and($response->getContent())->toBe($first->getContent(), $cause)
            ->and(neutralHeaders($response->headers->all()))
            ->toBe(neutralHeaders($first->headers->all()), $cause);
    }
});

it('says nothing about the host, the platform or a tenant', function (string $host): void {
    $content = (string) $this->get("http://{$host}/")->getContent();

    foreach ([$host, 'demo', 'www', 'nosuch', 'tenant', 'subdomain', 'OpenTibbStack', 'OTS', 'ots.test'] as $leak) {
        expect($content)->not->toContain($leak);
    }
})->with(neutralCauses());

it('loads nothing from a third party', function (): void {
    $content = (string) $this->get('http://nosuch.ots.test/')->getContent();

    expect($content)->not->toContain('http://')
        ->and($content)->not->toContain('https://')
        ->and($content)->not->toContain('src=')
        ->and($content)->not->toContain('<script')
        ->and($content)->not->toContain('<a ');
});

it('is not cacheable and not indexable', function (): void {
    $response = $this->get('http://nosuch.ots.test/');

    expect($response->headers->get('Cache-Control'))->toBe('no-store, private')
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($response->headers->get('Content-Type'))->toBe('text/html; charset=UTF-8');
});

it('sets no cookie and starts no session', function (string $uri): void {
    // The host gate runs before the session middleware, and RequireTenant is
    // ordered ahead of StartSession in the priority list. A stranger on an
    // unknown host is never handed a session to fill or a cookie to carry.
    $response = $this->get($uri);

    $response->assertNotFound();

    expect($response->headers->has('set-cookie'))->toBeFalse()
        ->and($response->headers->getCookies())->toBeEmpty();
})->with([
    'host gate' => 'http://nosuch.ots.test/',
    'tenant route on the central host' => 'http://ots.test/t5/tenant',
]);

it('answers a json request with json, identically for every cause', function (): void {
    $responses = array_map(
        fn (string $host) => $this->getJson("http://{$host}/"),
        neutralCauses(),
    );

    $first = array_shift($responses);

    $first->assertNotFound()->assertExactJson(['message' => 'Not found.']);

    foreach ($responses as $cause => $response) {
        expect($response->getStatusCode())->toBe(404, $cause)
            ->and($response->getContent())->toBe($first->getContent(), $cause)
            ->and(neutralHeaders($response->headers->all()))
            ->toBe(neutralHeaders($first->headers->all()), $cause);
    }
});

it('keeps the json answer as quiet as the html one', function (): void {
    $response = $this->getJson('http://demo.ots.test.evil.test/');

    expect($response->headers->get('Cache-Control'))->toBe('no-store, private')
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and((string) $response->getContent())->not->toContain('evil');
});
