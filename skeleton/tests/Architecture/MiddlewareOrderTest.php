<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use OpenTibbStack\Core\Access\CentralRoute;
use OpenTibbStack\Core\Access\PracticeRoute;
use OpenTibbStack\Core\Access\RequirePermission;
use OpenTibbStack\Core\Access\RouteDeclarations;
use OpenTibbStack\Core\Identity\EnforceSessionLifetime;
use OpenTibbStack\Core\Identity\RequirePasskeys;
use OpenTibbStack\Core\Identity\RequireRecentFactor;
use Tests\TestCase;

/*
 * The access declarations run before the CSRF check (Phase 2 task T9).
 *
 * This is a security rule and not a preference. `PreventRequestForgery` is not
 * in Laravel's own middleware priority list, and `SortedMiddleware` only
 * reorders entries that are in it, so until this task the CSRF check answered
 * before the host and identity rules: a POST with no token on a practice
 * subdomain was a **419** where the same POST on a host the platform has never
 * heard of is the neutral **404**. That difference tells a stranger that the
 * subdomain belongs to the platform, which is exactly what `NeutralNotFound`
 * exists to withhold.
 *
 * ## Why this is asserted here and not with a request
 *
 * Because no request can show it. `PreventRequestForgery::handle()` returns
 * early on `runningUnitTests()`, which is true for the whole suite, so CSRF
 * never fires under Pest and a feature test would pass with the middleware in
 * either order. The order itself is therefore read from the kernel and from a
 * real route's gathered middleware. `CentralHostSignInTest` proves the
 * behaviour that depends on it.
 *
 * `PublicRoute` is deliberately *not* moved. It enforces nothing, so its
 * position cannot leak anything today — but an `ots.public` POST route that is
 * reachable on a practice host would reintroduce the same difference, which
 * `skeleton/README.md` records under "what is not wired yet".
 */

uses(TestCase::class);

/**
 * The kernel's middleware priority list, in order.
 *
 * @return list<string>
 */
function t9Priority(): array
{
    $kernel = app(HttpKernel::class);

    expect($kernel)->toBeInstanceOf(Kernel::class);

    /** @var Kernel $kernel */
    return array_values($kernel->getMiddlewarePriority());
}

/**
 * Everything that runs for one named route, in the order it will run.
 *
 * @return list<string>
 */
function t9RouteMiddleware(string $name): array
{
    // The HTTP kernel is what copies the aliases, the groups and the priority
    // list onto the router (`syncMiddlewareToRouter`). Without resolving it
    // first the router expands nothing and this would read back `web` and
    // `ots.central:guest` as two opaque strings — which is a test that proves
    // nothing while passing.
    app(HttpKernel::class);

    $route = app(Router::class)->getRoutes()->getByName($name);

    expect($route)->not->toBeNull();

    return array_values(array_map(
        static fn (mixed $entry): string => is_string($entry) ? $entry : get_debug_type($entry),
        app(Router::class)->gatherRouteMiddleware($route),
    ));
}

/**
 * Where one class sits in a list, or -1 when it is not in it.
 *
 * @param  list<string>  $list
 */
function t9IndexOf(array $list, string $class): int
{
    foreach ($list as $index => $entry) {
        // A route's gathered middleware carries arguments: `ots.central:guest`
        // resolves to the class name with the argument appended.
        if ($entry === $class || str_starts_with($entry, $class.':')) {
            return $index;
        }
    }

    return -1;
}

it('puts both refusing declarations in the priority list before the CSRF check', function (): void {
    $priority = t9Priority();

    $central = t9IndexOf($priority, CentralRoute::class);
    $permission = t9IndexOf($priority, RequirePermission::class);
    $csrf = t9IndexOf($priority, PreventRequestForgery::class);

    expect($central)->toBeGreaterThan(-1)
        ->and($permission)->toBeGreaterThan(-1)
        // The CSRF middleware is in the list because bootstrap/app.php put it
        // there. Laravel does not: that is the whole defect this closes.
        ->and($csrf)->toBeGreaterThan(-1)
        ->and($central)->toBeLessThan($csrf)
        ->and($permission)->toBeLessThan($csrf);
});

it('puts the practice declaration before the CSRF check too', function (): void {
    // Task T10. `ots.practice` is the fourth declaration and the first one that
    // ever answers on a practice host with nobody signed in, so the ordering
    // that task T9 established for `ots.central` and `ots.can` has to hold for
    // it as well: a 419 on a practice host where an unknown host gives a 404 is
    // the oracle `NeutralNotFound` exists to prevent.
    //
    // The exchange path is additionally exempt from the check altogether
    // (`CsrfExemptionTest`), which is what removes the 419 from that one path
    // rather than merely ordering it behind the host rule. This assertion is
    // about the other practice routes, which keep full CSRF protection.
    $priority = t9Priority();

    $practice = t9IndexOf($priority, PracticeRoute::class);
    $central = t9IndexOf($priority, CentralRoute::class);
    $permission = t9IndexOf($priority, RequirePermission::class);
    $csrf = t9IndexOf($priority, PreventRequestForgery::class);

    expect($practice)->toBeGreaterThan(-1)
        ->and($central)->toBeLessThan($practice)
        ->and($practice)->toBeLessThan($permission)
        ->and($practice)->toBeLessThan($csrf);
});

it('keeps the practice declaration after the session has started', function (): void {
    // It reads the authenticated user in its bare mode, so a check that ran
    // before the session existed would read nobody and refuse everybody.
    expect(t9IndexOf(t9Priority(), StartSession::class))
        ->toBeLessThan(t9IndexOf(t9Priority(), PracticeRoute::class));
});

it('keeps both declarations after the session has started', function (): void {
    $priority = t9Priority();

    // Both read the authenticated user, and a check that runs before the
    // session exists would read nobody and refuse everybody.
    expect(t9IndexOf($priority, StartSession::class))
        ->toBeLessThan(t9IndexOf($priority, CentralRoute::class))
        ->and(t9IndexOf($priority, StartSession::class))
        ->toBeLessThan(t9IndexOf($priority, RequirePermission::class));
});

it('gathers the sign-in route as the pipeline will really run it', function (): void {
    // The pin, so that the two orderings below cannot pass by reading a list
    // that resolved to nothing.
    expect(t9RouteMiddleware('ots.sign-in'))->toBe([
        'Illuminate\Cookie\Middleware\EncryptCookies',
        'Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse',
        'Illuminate\Session\Middleware\StartSession',
        'Illuminate\View\Middleware\ShareErrorsFromSession',
        // Task T17: the session gate, after the session has started and before
        // everything that reads the user.
        'OpenTibbStack\Core\Identity\EnforceSessionLifetime',
        'OpenTibbStack\Core\Access\CentralRoute:guest',
        'Illuminate\Foundation\Http\Middleware\PreventRequestForgery',
        'Illuminate\Routing\Middleware\SubstituteBindings',
    ]);
});

it('runs the session gate after the session and before everything that reads the user', function (): void {
    // Task T17, decision 0026 section 5. Four orderings, and each is a rule
    // rather than a preference:
    //
    //  - after StartSession, because a gate that ran before the session exists
    //    would read nothing;
    //  - before the three declarations, because all three read the authenticated
    //    user and a dead session must not reach a check that would admit it;
    //  - before PreventRequestForgery, for task T9's reason: a 419 a dead session
    //    could reach on a practice host, where an unknown host gives the neutral
    //    404, is the oracle NeutralNotFound exists to prevent.
    $priority = t9Priority();

    $gate = t9IndexOf($priority, EnforceSessionLifetime::class);

    expect($gate)->toBeGreaterThan(-1)
        ->and(t9IndexOf($priority, StartSession::class))->toBeLessThan($gate)
        ->and(t9IndexOf($priority, ShareErrorsFromSession::class))->toBeLessThan($gate)
        ->and($gate)->toBeLessThan(t9IndexOf($priority, CentralRoute::class))
        ->and($gate)->toBeLessThan(t9IndexOf($priority, PracticeRoute::class))
        ->and($gate)->toBeLessThan(t9IndexOf($priority, RequirePermission::class))
        ->and($gate)->toBeLessThan(t9IndexOf($priority, PreventRequestForgery::class));
});

it('gathers the session gate on a route of every declaration', function (string $name): void {
    // It is in the web group rather than declared per route, so a route added
    // later cannot be registered without it — including an `ots.public` one,
    // which is the declaration that enforces nothing else at all.
    expect(t9IndexOf(t9RouteMiddleware($name), EnforceSessionLifetime::class))->toBeGreaterThan(-1);
})->with([
    'ots.public' => 'ots.sign-in',
    'ots.central:guest' => 'ots.session-ended',
    'ots.central' => 'ots.account',
    'ots.central:pending' => 'ots.sign-in.totp',
    'ots.practice:guest' => 'ots.practice.arrive',
    'ots.practice' => 'ots.practice.home',
]);

it('keeps the session gate out of the four access declarations', function (): void {
    // It is not one: RouteDeclarations counts four aliases, so a route carrying
    // the gate still declares exactly one access rule.
    expect(RouteDeclarations::aliases())->not->toContain(EnforceSessionLifetime::ALIAS)
        ->and(RouteDeclarations::aliases())->toHaveCount(4);
});

it('runs the host rule before the CSRF check on the real sign-in route', function (string $name): void {
    $middleware = t9RouteMiddleware($name);

    $central = t9IndexOf($middleware, CentralRoute::class);
    $csrf = t9IndexOf($middleware, PreventRequestForgery::class);

    expect($central)->toBeGreaterThan(-1)
        ->and($csrf)->toBeGreaterThan(-1)
        ->and($central)->toBeLessThan($csrf);
})->with([
    'ots.sign-in',
    'ots.sign-in.attempt',
    'ots.sign-out',
    // The second factor (task T12). Same rule, same reason: a POST refused by
    // CSRF before the host rule would answer 419 on a practice subdomain where
    // everything else answers the neutral 404.
    'ots.sign-in.totp.enrol',
    'ots.sign-in.totp.enrol.attempt',
    'ots.sign-in.totp',
    'ots.sign-in.totp.attempt',
    // Passkeys (task T13). The reason matters more here than anywhere: these
    // routes also carry `ots.passkeys`, which answers the neutral not-found page
    // when passkeys are off, and it must never answer before the host rule — a
    // practice subdomain and an installation with passkeys off have to give the
    // same bytes. `ots.passkeys` is deliberately absent from the priority list,
    // so the sorter leaves it after everything prioritised.
    'ots.sign-in.second-factor',
    'ots.sign-in.passkey.enrol',
    'ots.sign-in.passkey.enrol.attempt',
    'ots.sign-in.passkey',
    'ots.sign-in.passkey.attempt',
]);

it('runs the host rule before the passkey availability check', function (string $name): void {
    // Not an ordering preference: if `ots.passkeys` answered first, an
    // installation with passkeys off would give its neutral page on a practice
    // subdomain *before* the host rule did, which is the same bytes today and a
    // different code path — and any later change to either page would turn that
    // into an oracle for whether a subdomain belongs to the platform.
    $middleware = t9RouteMiddleware($name);

    $central = t9IndexOf($middleware, CentralRoute::class);
    $passkeys = t9IndexOf($middleware, RequirePasskeys::class);

    expect($central)->toBeGreaterThan(-1)
        ->and($passkeys)->toBeGreaterThan(-1)
        ->and($central)->toBeLessThan($passkeys);
})->with([
    'ots.sign-in.passkey.enrol',
    'ots.sign-in.passkey.enrol.attempt',
    'ots.sign-in.passkey',
    'ots.sign-in.passkey.attempt',
]);

it('still runs the CSRF check on both sign-in POSTs', function (string $name): void {
    // Moving the declaration ahead of the CSRF check must not become removing
    // the CSRF check.
    expect(t9IndexOf(t9RouteMiddleware($name), PreventRequestForgery::class))->toBeGreaterThan(-1);
})->with(['ots.sign-in.attempt', 'ots.sign-out']);

it('runs the recent-factor gate after the permission check and before the CSRF check', function (): void {
    // Task T17 PR B, decision 0026 section 13. Three orderings, each a rule:
    //
    //  - after the session gate, because asking a session that is already over to
    //    prove itself again is the wrong question;
    //  - after the three declarations, because somebody who holds no identity, or
    //    holds it but not the permission, must meet that declaration's own answer.
    //    A prompt to confirm says "this route exists and you may use it", which
    //    AccessDenied's 403 does not say of a route the person has no permission
    //    on;
    //  - before PreventRequestForgery, for the reason every server-resolved
    //    refusal above it answers first.
    //
    // It is in the priority list at all, which `ots.passkeys` deliberately is not:
    // the list is what the sorter orders a route's middleware by, and an alias
    // left out of it lands after every prioritised entry — which would put this
    // after the CSRF check.
    $priority = t9Priority();

    $recent = t9IndexOf($priority, RequireRecentFactor::class);

    expect($recent)->toBeGreaterThan(-1)
        ->and(t9IndexOf($priority, EnforceSessionLifetime::class))->toBeLessThan($recent)
        ->and(t9IndexOf($priority, CentralRoute::class))->toBeLessThan($recent)
        ->and(t9IndexOf($priority, PracticeRoute::class))->toBeLessThan($recent)
        ->and(t9IndexOf($priority, RequirePermission::class))->toBeLessThan($recent)
        ->and($recent)->toBeLessThan(t9IndexOf($priority, PreventRequestForgery::class));
});

it('keeps the recent-factor gate out of the four access declarations', function (): void {
    // It is not one: RouteDeclarations counts four aliases, so a route carrying
    // it still declares exactly one access rule and the pinned route table is
    // unchanged.
    expect(RouteDeclarations::aliases())->not->toContain(RequireRecentFactor::ALIAS)
        ->and(RouteDeclarations::aliases())->toHaveCount(4);
});

it('puts no recent-factor gate on any production route yet', function (): void {
    // Task T17 PR B ships the middleware, the page and the audit action; task T16
    // is the first consumer. This is the assertion that says so, so that the day
    // a route gains the alias it is a visible diff in this file rather than a
    // silent change to what the platform asks for.
    app(HttpKernel::class);

    $gated = [];

    foreach (app(Router::class)->getRoutes()->getRoutes() as $route) {
        if (t9IndexOf(
            array_values(array_map(
                static fn (mixed $entry): string => is_string($entry) ? $entry : get_debug_type($entry),
                app(Router::class)->gatherRouteMiddleware($route),
            )),
            RequireRecentFactor::class,
        ) > -1) {
            $gated[] = $route->methods()[0].' /'.ltrim($route->uri(), '/');
        }
    }

    expect($gated)->toBe([]);
});

it('runs the host rule before the recent-factor prompt on every re-authentication route', function (string $name): void {
    // The three pages themselves carry no `ots.recent` — a prompt that required
    // itself would be a redirect loop — and they keep the ordering every other
    // central route has: the host rule answers before the CSRF check, so a POST
    // with no token on a practice subdomain is the neutral 404 and not a 419.
    $middleware = t9RouteMiddleware($name);

    expect(t9IndexOf($middleware, RequireRecentFactor::class))->toBe(-1)
        ->and(t9IndexOf($middleware, CentralRoute::class))->toBeGreaterThan(-1)
        ->and(t9IndexOf($middleware, CentralRoute::class))
        ->toBeLessThan(t9IndexOf($middleware, PreventRequestForgery::class));
})->with([
    'ots.re-authenticate',
    'ots.re-authenticate.attempt',
    'ots.re-authenticate.passkey.attempt',
]);

it('runs the host rule before the passkey availability check on the confirmation POST', function (): void {
    // The same rule the four sign-in passkey routes have, for the same reason: an
    // installation with passkeys off must not answer its neutral page before the
    // host rule did.
    $middleware = t9RouteMiddleware('ots.re-authenticate.passkey.attempt');

    $central = t9IndexOf($middleware, CentralRoute::class);
    $passkeys = t9IndexOf($middleware, RequirePasskeys::class);

    expect($central)->toBeGreaterThan(-1)
        ->and($passkeys)->toBeGreaterThan(-1)
        ->and($central)->toBeLessThan($passkeys);
});

it('does not trust a same-site origin', function (): void {
    // PreventRequestForgery accepts `Sec-Fetch-Site: same-origin` always, and
    // `same-site` only when this flag is on. Every practice subdomain is
    // same-site with the sign-in host, so turning it on would make
    // demo.ots.test a trusted origin for the central host.
    $flag = new ReflectionProperty(PreventRequestForgery::class, 'allowSameSite');

    expect($flag->getValue())->toBeFalse();
});
