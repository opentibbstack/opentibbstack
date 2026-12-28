<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use OpenTibbStack\Core\Access\RouteDeclarations;
use OpenTibbStack\Core\Identity\EnforceSessionLifetime;
use Tests\TestCase;

/*
 * Every route a browser can reach runs the session gate (MASTERPLAN Phase 2
 * deliverable 13, decision 0026 section 5, task T17).
 *
 * `MiddlewareOrderTest` pins **where** the gate sits. This pins **that it is
 * there at all**, on every registered route, so that a route added later cannot
 * quietly be the one a dead session still works on. It is a property rather than
 * a list: nothing here names a path.
 *
 * The health endpoint is the one exemption, and it is not an exemption this file
 * grants — `/up` is registered by `withRouting(health:)` outside the `web` group
 * and starts no session at all, so there is nothing for a gate to read. It is the
 * same route `RouteDeclarations::isExempt()` already excuses from declaring an
 * access rule.
 */

uses(TestCase::class);

/**
 * Every registered route.
 *
 * @return list<Route>
 */
function t17RegisteredRoutes(): array
{
    app(HttpKernel::class);

    return array_values(app(Router::class)->getRoutes()->getRoutes());
}

it('finds a route table to scan', function (): void {
    // Without this, every scan below could pass by reading no routes at all.
    expect(count(t17RegisteredRoutes()))->toBeGreaterThan(10);
});

it('runs the gate on every route but the health endpoint', function (): void {
    $without = [];

    foreach (t17RegisteredRoutes() as $route) {
        $middleware = app(Router::class)->gatherRouteMiddleware($route);

        $found = false;

        foreach ($middleware as $entry) {
            if (is_string($entry) && str_starts_with($entry, EnforceSessionLifetime::class)) {
                $found = true;
            }
        }

        if (! $found) {
            $without[] = $route->methods()[0].' /'.ltrim($route->uri(), '/');
        }
    }

    expect($without)->toBe(['GET /up']);
});

it('finds the health endpoint exempt from declaring an access rule too', function (): void {
    // The probe for the one entry in the list above: it is the same route, excused
    // by the same reasoning, and not a second exemption nobody reviewed.
    $health = array_values(array_filter(
        t17RegisteredRoutes(),
        static fn (Route $route): bool => RouteDeclarations::isExempt($route),
    ));

    expect($health)->toHaveCount(1)
        ->and($health[0]->uri())->toBe('up');
});

it('reads which declarations admit a stranger off the declaration itself', function (): void {
    // What the gate does after ending a dead session: a route that admits
    // somebody with no identity carries on as a stranger, and any other route is
    // answered with the session-ended page. Asserted over the real route table,
    // so the answer for each registered route is a reviewed fact.
    $admitting = [];

    foreach (t17RegisteredRoutes() as $route) {
        if (RouteDeclarations::isExempt($route)) {
            continue;
        }

        if (RouteDeclarations::admitsWithoutIdentity($route)) {
            $admitting[] = $route->methods()[0].' /'.ltrim($route->uri(), '/');
        }
    }

    expect($admitting)->toBe([
        // ots.public
        'GET /',
        // ots.central:guest — the sign-in screen, the sign-out POST and the
        // session-ended page
        'GET /sign-in',
        'POST /sign-in',
        'POST /sign-out',
        'GET /session-ended',
        // ots.central:pending — a verified password and nothing further
        'GET /sign-in/totp/enrol',
        'POST /sign-in/totp/enrol',
        'GET /sign-in/totp',
        'POST /sign-in/totp',
        'GET /sign-in/second-factor',
        'POST /sign-in/continue',
        'GET /sign-in/recovery',
        'POST /sign-in/recovery',
        'POST /sign-in/recovery-codes',
        // ots.practice:guest — the exchange, which is the request that creates
        // the identity on a practice host
        'GET /practice/enter',
        'POST /practice/enter',
        // ots.central:pending again, with the passkey availability check beside
        // it
        'GET /sign-in/passkey/enrol',
        'POST /sign-in/passkey/enrol',
        'GET /sign-in/passkey',
        'POST /sign-in/passkey',
    ]);
});

it('refuses to admit a stranger on a route that needs an identity', function (): void {
    // The other half of the list above, named rather than left as a remainder:
    // these are the routes a dead session is answered on with the session-ended
    // page.
    $needing = [];

    foreach (t17RegisteredRoutes() as $route) {
        if (RouteDeclarations::isExempt($route) || RouteDeclarations::admitsWithoutIdentity($route)) {
            continue;
        }

        $needing[] = $route->methods()[0].' /'.ltrim($route->uri(), '/');
    }

    expect($needing)->toBe([
        'GET /account',
        'POST /handoff',
        'GET /handoff/issue',
        // Re-authentication (task T17 PR B). The bare ots.central, so a dead
        // session meets the session-ended page here and never the prompt to
        // confirm: a session that is already over has nothing left to confirm
        // about.
        'GET /re-authenticate',
        'POST /re-authenticate',
        'POST /re-authenticate/passkey',
        'GET /practice',
        'POST /practice/sign-out',
    ]);
});
