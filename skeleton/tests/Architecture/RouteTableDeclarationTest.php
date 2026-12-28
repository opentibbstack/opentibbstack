<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Kernel as FoundationKernel;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Route;
use OpenTibbStack\Core\Access\DeclarationRefusal;
use OpenTibbStack\Core\Access\PracticeRoute;
use OpenTibbStack\Core\Access\PublicRoute;
use OpenTibbStack\Core\Access\RequirePermission;
use OpenTibbStack\Core\Access\RouteDeclarations;
use Tests\TestCase;

/*
 * CI fails if a route with no declared permission exists (Phase 2 deliverable 10,
 * acceptance check: "A route with no declared permission is refused, and CI
 * fails if such a route exists", task T7).
 *
 * The second half of that sentence. `RouteDeclarationTest` proves the refusal
 * over real requests; this file is the half that fails the check command before
 * anybody serves a request at all.
 *
 * It is a Pest architecture test rather than a Deptrac layer or a PHPStan rule
 * because neither checker can see a route table: Deptrac analyses classes and
 * does not read routes/ (MASTERPLAN's carried open item), and a declaration is a
 * value in a middleware list, not a class dependency.
 *
 * ## Why this file does not pass by finding nothing
 *
 * The application ships two routes today — `/` and the health endpoint — so a
 * scan on its own would be near enough vacuous, and would stay green through the
 * whole phase that adds the screens. Four things make it bite now:
 *
 *  1. the route table is pinned as an exact list, so a new route is a visible
 *     diff in this file rather than a silent pass;
 *  2. probe routes registered here prove the checker refuses each way a
 *     declaration can be wrong;
 *  3. the middleware groups and the global stack are checked too, because a
 *     declaration there would declare for every route at once and make the rule
 *     pass while checking nothing;
 *  4. the count of scanned routes is asserted, so an empty table fails.
 */

uses(TestCase::class);

/**
 * Every registered route, after the application has booted.
 *
 * @return list<RegisteredRoute>
 */
function t7RegisteredRoutes(): array
{
    return array_values(Route::getRoutes()->getRoutes());
}

/**
 * How a route is written in the pin: method, URI and what it declares.
 */
function t7RouteSignature(RegisteredRoute $route): string
{
    $declarations = array_map(
        static fn (array $declaration): string => $declaration['alias']
            .($declaration['arguments'] === [] ? '' : ':'.implode(',', $declaration['arguments'])),
        RouteDeclarations::declarationsOn($route),
    );

    return implode('|', $route->methods()).' /'.ltrim($route->uri(), '/')
        .' => '.($declarations === [] ? 'nothing' : implode(' + ', $declarations));
}

it('finds a route table to scan', function (): void {
    // Without this the scan below could pass by finding no routes at all.
    expect(count(t7RegisteredRoutes()))->toBeGreaterThanOrEqual(2);
});

it('is the route table this release ships', function (): void {
    // The pin. Every route the application registers, with its declaration, in
    // one hand-edited list: adding a route means editing this file, which puts
    // the question in front of a reviewer. The health endpoint is Laravel's own
    // and declares nothing, which is the one exemption.
    //
    // A third and fourth route were here when this file was written: GET and PUT
    // `/storage/{path}`, registered by the filesystem service provider because
    // `filesystems.disks.local.serve` defaulted to true, reading and writing
    // `storage/app/private` with no declaration and no way to add one. They are
    // gone because that option is now false; see config/filesystems.php.
    expect(array_map(t7RouteSignature(...), t7RegisteredRoutes()))->toBe([
        'GET|HEAD /up => nothing',
        'GET|HEAD / => ots.public',
        // Central sign-in (task T9). ots.central:guest is the central host rule
        // with the identity requirement lifted; ots.public would have served the
        // screen on every practice subdomain as well.
        'GET|HEAD /sign-in => ots.central:guest',
        'POST /sign-in => ots.central:guest',
        'POST /sign-out => ots.central:guest',
        // Where a browser lands when the session gate has ended its session
        // (task T17). ots.central:guest, because a browser arriving here has no
        // session at all by then — and so that a practice host answers it with
        // the neutral page like every other central path, which is why a practice
        // host redirects to the central origin rather than to a path of its own.
        'GET|HEAD /session-ended => ots.central:guest',
        // The second factor (task T12). ots.central:pending is the central host
        // rule admitting a session that holds a verified password and nothing
        // further; guest would serve these to every stranger who can reach the
        // host, and the bare alias asks for an identity that nothing creates
        // before task T14.
        'GET|HEAD /sign-in/totp/enrol => ots.central:pending',
        'POST /sign-in/totp/enrol => ots.central:pending',
        'GET|HEAD /sign-in/totp => ots.central:pending',
        'POST /sign-in/totp => ots.central:pending',
        // Where a passed second factor lands (task T13). A GET of its own because
        // a passkey ceremony answers JSON, so the page needs somewhere to send
        // the browser; the authenticator route renders the same view in place.
        'GET|HEAD /sign-in/second-factor => ots.central:pending',
        // Finishing the sign-in (task T14). ots.central:pending, because the
        // session it acts on is a pending one: this is the request that stops it
        // being pending. A POST, because it changes what the browser is.
        'POST /sign-in/continue => ots.central:pending',
        // Recovery codes (task T14 PR B). The same ots.central:pending
        // declaration, and deliberately not in the ots.passkeys group below: a
        // recovery code needs no ceremony and no secure context, which is most of
        // the point of having one. The creation route is a POST with no GET
        // beside it — a GET that minted credentials could be triggered from an
        // <img> tag, and a GET that reissued them on reload would hand a fresh
        // set to a back button — and its response is the only one that ever
        // carries the codes.
        'GET|HEAD /sign-in/recovery => ots.central:pending',
        'POST /sign-in/recovery => ots.central:pending',
        'POST /sign-in/recovery-codes => ots.central:pending',
        // Where a signed-in person lands (task T14). The first route to declare
        // the bare ots.central — an identity, and no current practice — which is
        // a mode that has existed since task T7 and asked for an identity that
        // nothing created until this task called the guard.
        'GET|HEAD /account => ots.central',
        // The two central legs of the handoff (task T10 PR B). The bare
        // ots.central and not guest: a handoff starts from a signed-in central
        // session, and there is nothing here for a stranger to start. Leg 1 is a
        // POST because it writes — the chosen practice is remembered in the
        // central session so that leg 3 does not take it from a query — and leg 3
        // is a GET because leg 2 is a redirect from another host and a redirect
        // cannot be a POST.
        'POST /handoff => ots.central',
        'GET|HEAD /handoff/issue => ots.central',
        // Re-authentication for a sensitive action (task T17 PR B, decision 0026
        // section 13). The bare ots.central, which is the state these screens are
        // for: a signed-in identity on a central host.
        //
        // None of them appears here carrying `ots.recent`, and that is the point
        // of the table rather than an omission from it — the alias is not an access
        // declaration, so it does not show, and a prompt that required a recent
        // factor of itself would be a loop. The passkey POST also carries
        // `ots.passkeys`, which does not show for the same reason the four sign-in
        // passkey routes' does not.
        'GET|HEAD /re-authenticate => ots.central',
        'POST /re-authenticate => ots.central',
        'POST /re-authenticate/passkey => ots.central',
        // Inside a practice (task T10 PR B). The first routes in OTS on a
        // practice host. The two handoff legs declare ots.practice:guest, because
        // the exchange is the request that creates the identity on that host; the
        // landing page and sign-out declare the bare ots.practice, which is a
        // membership and deliberately not a permission.
        //
        // POST /practice/enter is the one CSRF-exempt path in OTS, pinned to
        // exactly that path by CsrfExemptionTest. Sign-out is not exempt.
        'GET|HEAD /practice/enter => ots.practice:guest',
        'POST /practice/enter => ots.practice:guest',
        'GET|HEAD /practice => ots.practice',
        'POST /practice/sign-out => ots.practice',
        // Passkeys (task T13). These four carry `ots.passkeys` as well, which is
        // not an access declaration and so does not appear here: it answers the
        // neutral not-found page when passkeys are switched off. The routes are
        // registered either way, so this table is the same in every environment.
        'GET|HEAD /sign-in/passkey/enrol => ots.central:pending',
        'POST /sign-in/passkey/enrol => ots.central:pending',
        'GET|HEAD /sign-in/passkey => ots.central:pending',
        'POST /sign-in/passkey => ots.central:pending',
    ]);
});

it('has a declaration on every route but the health endpoint', function (): void {
    $declarations = app(RouteDeclarations::class);

    $offenders = [];

    foreach (t7RegisteredRoutes() as $route) {
        $refusal = $declarations->refusalFor($route);

        if ($refusal !== null) {
            $offenders[] = $route->uri().': '.$refusal->reason();
        }
    }

    expect($offenders)->toBe([]);
});

it('exempts the health endpoint and nothing else', function (): void {
    $exempt = array_values(array_filter(
        array_map(static fn (RegisteredRoute $route): string => $route->uri(), t7RegisteredRoutes()),
        static fn (string $uri): bool => $uri === RouteDeclarations::HEALTH_URI,
    ));

    expect($exempt)->toBe([RouteDeclarations::HEALTH_URI]);
});

it('keeps every declared permission in the registry', function (): void {
    $declarations = app(RouteDeclarations::class);

    $unknown = [];

    foreach (t7RegisteredRoutes() as $route) {
        if ($declarations->refusalFor($route) === DeclarationRefusal::UnregisteredPermission) {
            $unknown[] = $route->uri();
        }
    }

    // A misspelt or renamed permission on a route fails here rather than
    // becoming a guard nobody can satisfy. The registry answers with no
    // database and no tenant, which is why this can be a test (task T3).
    expect($unknown)->toBe([]);
});

it('declares nothing in a middleware group or in the global stack', function (): void {
    /** @var FoundationKernel $kernel */
    $kernel = app(HttpKernel::class);

    $offenders = [];

    foreach ($kernel->getMiddlewareGroups() as $group => $middleware) {
        $found = RouteDeclarations::declarationAliasesIn((array) $middleware);

        if ($found !== []) {
            $offenders[] = 'group '.$group.': '.implode(', ', $found);
        }
    }

    $global = RouteDeclarations::declarationAliasesIn($kernel->getGlobalMiddleware());

    if ($global !== []) {
        $offenders[] = 'global: '.implode(', ', $global);
    }

    // A declaration in `web`, in `api` or in the global stack would declare for
    // every route at once. Every route would then pass this file, and nothing
    // would be declared per route — which is the whole rule.
    expect($offenders)->toBe([]);
});

it('finds a declaration pushed into a middleware group', function (): void {
    // The probe for the check above: it asserts on an empty list, so without
    // this it could pass by reading groups it cannot see.
    $groups = ['web' => ['web-middleware', PublicRoute::ALIAS], 'api' => ['throttle:api']];

    $offenders = [];

    foreach ($groups as $group => $middleware) {
        $found = RouteDeclarations::declarationAliasesIn($middleware);

        if ($found !== []) {
            $offenders[] = 'group '.$group.': '.implode(', ', $found);
        }
    }

    expect($offenders)->toBe(['group web: '.PublicRoute::ALIAS]);
});

it('refuses each way a route declaration can be wrong', function (array $middleware, DeclarationRefusal $expected): void {
    // Probe routes, in the pattern `TenantStateMatrixTest` uses for a surface
    // that does not exist yet. They prove the checker fails, rather than proving
    // that the repository happens to be clean today.
    Route::middleware($middleware)->get('/t7/checker-probe', static fn (): string => 'probe');

    $probe = collect(t7RegisteredRoutes())
        ->first(static fn (RegisteredRoute $route): bool => $route->uri() === 't7/checker-probe');

    expect($probe)->not->toBeNull()
        ->and(app(RouteDeclarations::class)->refusalFor($probe))->toBe($expected);
})->with([
    'nothing' => [[], DeclarationRefusal::Missing],
    'unrelated middleware only' => [['web', 'ots.tenant'], DeclarationRefusal::Missing],
    'two declarations' => [
        [PublicRoute::ALIAS, RequirePermission::ALIAS.':core.roles.view'],
        DeclarationRefusal::Several,
    ],
    'ots.can with no name' => [[RequirePermission::ALIAS.':'], DeclarationRefusal::PermissionNameMissing],
    'ots.can with two names' => [
        [RequirePermission::ALIAS.':core.roles.view,core.roles.manage'],
        DeclarationRefusal::SeveralPermissionNames,
    ],
    'a permission the code does not offer' => [
        [RequirePermission::ALIAS.':core.roles.veiw'],
        DeclarationRefusal::UnregisteredPermission,
    ],
    // Task T10. The fourth alias is read by the same parser, so a mode nobody
    // offers fails the check command exactly as an unknown central mode does.
    'ots.practice with a mode nobody offers' => [
        [PracticeRoute::ALIAS.':gust'],
        DeclarationRefusal::UnknownPracticeMode,
    ],
    'ots.practice with an empty mode' => [
        [PracticeRoute::ALIAS.':'],
        DeclarationRefusal::UnknownPracticeMode,
    ],
    'ots.practice with two modes' => [
        [PracticeRoute::ALIAS.':guest,guest'],
        DeclarationRefusal::UnknownPracticeMode,
    ],
    'ots.practice beside a permission' => [
        [PracticeRoute::ALIAS, RequirePermission::ALIAS.':core.roles.view'],
        DeclarationRefusal::Several,
    ],
]);

it('accepts each legal declaration', function (array $middleware): void {
    Route::middleware($middleware)->get('/t7/checker-ok', static fn (): string => 'probe');

    $probe = collect(t7RegisteredRoutes())
        ->first(static fn (RegisteredRoute $route): bool => $route->uri() === 't7/checker-ok');

    expect(app(RouteDeclarations::class)->refusalFor($probe))->toBeNull();
})->with([
    'public' => [[PublicRoute::ALIAS]],
    'central' => [['ots.central']],
    'a permission' => [[RequirePermission::ALIAS.':core.memberships.manage']],
    // Task T10, both modes.
    'practice' => [[PracticeRoute::ALIAS]],
    'practice as a guest' => [[PracticeRoute::ALIAS.':'.PracticeRoute::GUEST_MODE]],
]);

it('knows exactly four declaration aliases', function (): void {
    // Three until task T10. The list is pinned so that a fifth is a visible diff
    // in this file rather than a silent widening of what a route may say.
    expect(RouteDeclarations::aliases())->toBe([
        'ots.public',
        'ots.central',
        'ots.practice',
        'ots.can',
    ]);
});
