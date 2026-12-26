<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use OpenTibbStack\Core\Access\CentralRoute;
use OpenTibbStack\Core\Access\PublicRoute;
use OpenTibbStack\Core\Access\RequirePermission;
use OpenTibbStack\Core\Access\RouteDeclarationInvalid;
use OpenTibbStack\Core\Exceptions\AccessDenied;
use OpenTibbStack\Core\Exceptions\TenantLookupUnavailable;
use OpenTibbStack\Core\Exceptions\TenantWriteRefused;
use OpenTibbStack\Core\Identity\RequirePasskeys;
use OpenTibbStack\Core\Identity\SignInUnavailable;
use OpenTibbStack\Core\Tenancy\CentralHosts;
use OpenTibbStack\Core\Tenancy\NeutralNotFound;
use OpenTibbStack\Core\Tenancy\RequireTenant;
use OpenTibbStack\Core\Tenancy\ResolveTenant;
use Spatie\Multitenancy\Exceptions\NoCurrentTenant;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/*
|--------------------------------------------------------------------------
| HTTP wiring for tenancy
|--------------------------------------------------------------------------
|
| This file is the one place the tenancy HTTP pieces from Phase 1 task T5 are
| wired. Core supplies the classes; nothing about which middleware runs where,
| or which exception becomes which page, is decided anywhere else.
|
| ResolveTenant is prepended to the global stack, so the host rule — one of the
| central hosts, or a host that resolves to a tenant, and nothing else — is
| applied before routing, before the session starts and before any cookie is
| queued. The `/up` health endpoint is the one exemption, and it is exempted
| inside that middleware rather than here, so the exemption sits next to the
| rule it bends.
|
| RequireTenant is registered ahead of StartSession in the priority list rather
| than relying on the order a route group declares, because the priority list is
| what Laravel sorts a route's middleware by. A tenant-only route refused on the
| central host therefore never starts a session and never sets a cookie.
|
| Phase 2 task T7 adds the three access declarations to the same alias list:
| ots.public, ots.central and ots.can:<permission>. Every route declares exactly
| one of them. The refusal of a route that declares none is not wired here and
| cannot be: it is on the router's own RouteMatched event, inside core, because
| a rule registered in this file as middleware would be a rule the next route
| can be registered outside of. What this file decides is the same thing it
| decides for tenancy — which exception becomes which page.
|
| Trusted hosts are built from the same central hosts, but they are not the host
| rule and cannot be: the middleware runs after spatie's boot-time tenant
| determination, and it switches itself off in the local environment and under
| the test runner. Its job here is URL generation and redirects. The patterns
| themselves are CentralHosts::trustedHostPatterns(), so this file picks neither
| the hosts nor the shape of the patterns and a unit test can read both.
|
*/

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(ResolveTenant::class);

        $middleware->alias([
            RequireTenant::ALIAS => RequireTenant::class,
            PublicRoute::ALIAS => PublicRoute::class,
            CentralRoute::ALIAS => CentralRoute::class,
            RequirePermission::ALIAS => RequirePermission::class,
            // Not an access declaration (Phase 2 task T13). The four passkey
            // routes declare ots.central:pending and carry this alias as well;
            // RouteDeclarations counts only the three aliases above, so the
            // route still declares exactly one rule and the pinned route table
            // still reads ots.central:pending whether passkeys are on or off.
            // It is deliberately left out of the priority list below, so the
            // sorter leaves it after the prioritised entries and the host rule
            // always answers first: a practice host and an installation with
            // passkeys off must give the same neutral page.
            RequirePasskeys::ALIAS => RequirePasskeys::class,
        ]);

        $middleware->prependToPriorityList(before: StartSession::class, prepend: RequireTenant::class);

        // The three declarations run after the session has started, because two
        // of them read the authenticated user and a check that runs before the
        // session exists would read nobody and refuse everybody.
        //
        // The two that refuse — ots.central and ots.can — run *before* the CSRF
        // middleware, and that ordering is a security rule rather than a
        // preference (Phase 2 task T9). PreventRequestForgery is not in
        // Laravel's own priority list, and SortedMiddleware only reorders
        // entries that are in it, so with these three appended after
        // SubstituteBindings the CSRF check answered first: a POST with no token
        // on a practice subdomain was a 419 where the same POST on an unknown
        // host is the neutral 404, which is exactly the oracle NeutralNotFound
        // exists to prevent. Putting PreventRequestForgery into the list
        // immediately after CentralRoute is what makes the sorter move it;
        // prependToPriorityList(before: PreventRequestForgery::class, …) does
        // not work, because Kernel::addToMiddlewarePriorityRelative() appends to
        // the end of the list when the named middleware is absent from it.
        //
        // PublicRoute stays after SubstituteBindings. It enforces nothing, so
        // its position cannot leak anything today — but see "what is not wired
        // yet" in skeleton/README.md: an ots.public POST route reachable on a
        // practice host would reintroduce the same 419-versus-404 difference.
        //
        // The position is pinned here rather than left to the order a route
        // group happens to declare, for the reason RequireTenant is pinned: the
        // priority list is what Laravel sorts a route's middleware by.
        $middleware->appendToPriorityList(after: ShareErrorsFromSession::class, append: CentralRoute::class);
        $middleware->appendToPriorityList(after: CentralRoute::class, append: RequirePermission::class);
        $middleware->appendToPriorityList(after: RequirePermission::class, append: PreventRequestForgery::class);
        $middleware->appendToPriorityList(after: SubstituteBindings::class, append: PublicRoute::class);

        $middleware->trustHosts(
            at: static fn (): array => app(CentralHosts::class)->trustedHostPatterns(),
            subdomains: false,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // One neutral answer, whatever the cause. NoCurrentTenant covers code
        // that expects a tenant and throws instead of returning, including
        // spatie's own NeedsTenant middleware if an application adds it.
        $exceptions->render(
            fn (NoCurrentTenant $e, Request $request) => app(NeutralNotFound::class)->response($request),
        );

        // Laravel's handler turns a host it considers suspicious into its own
        // 404 with its own body, which would be a second, different not-found
        // page for a malformed-host cause and would break the promise that
        // every cause answers identically.
        $exceptions->render(
            fn (SuspiciousOperationException $e, Request $request) => app(NeutralNotFound::class)->response($request),
        );

        // A landlord database that cannot be reached fails closed as a 503. It
        // is never answered with the not-found page: an outage is not a
        // statement that a practice does not exist.
        $exceptions->render(
            fn (TenantLookupUnavailable $e, Request $request) => app(NeutralNotFound::class)->unavailable($request),
        );

        // A write refused because the practice is read-only (decision 0008,
        // task T10). A 403 and not a 404: the address exists and the request was
        // well formed; what was refused is the change. The message is the
        // exception's own, which names the state and the tenant id and never the
        // practice name (decision 0015) or the statement (AGENTS.md rule 11).
        //
        // The status is set here, in the application, rather than on the
        // exception: a core exception that carried an HTTP status would decide
        // the shape of an answer for every surface, including a console command
        // and a queued job, where there is none.
        // A route that declares nothing, declares two things, or declares an
        // ots.can the check command refuses (Phase 2 task T7). It is answered
        // with the neutral page: a misconfigured route tells a stranger nothing
        // about itself, not even that it is misconfigured. The exception is
        // still reported, because an operator has to see it — the same defect is
        // in every deployment of that release.
        $exceptions->render(
            fn (RouteDeclarationInvalid $e, Request $request) => app(NeutralNotFound::class)->response($request),
        );

        // A sign-in whose audit entry could not be written (Phase 2 task T9).
        // The password was right and rule 18 says a login writes an entry, so
        // the honest outcome is that nothing happened: a 503, and never the
        // sign-in refusal sentence, which would tell somebody their correct
        // password was wrong. The message is the exception's own and names no
        // address, no identity and no driver.
        $exceptions->render(fn (SignInUnavailable $e, Request $request) => $request->expectsJson()
            ? response()->json(['message' => $e->getMessage()], SymfonyResponse::HTTP_SERVICE_UNAVAILABLE)
            : response()->view(
                'errors.unavailable',
                ['message' => $e->getMessage()],
                SymfonyResponse::HTTP_SERVICE_UNAVAILABLE,
            ));

        // A signed-in person on a route whose permission they do not hold
        // (task T7). A 403 and not the neutral page, and only for this one cause:
        // the requester is signed in and belongs to this practice, so "not found"
        // would send a colleague to the wrong question. Every other access
        // refusal — no identity, no current tenant, a central screen reached on a
        // practice subdomain — is answered by the middleware itself with the
        // neutral page.
        //
        // The message is the exception's own and names no permission, no role,
        // no identity and no tenant.
        $exceptions->render(fn (AccessDenied $e, Request $request) => $request->expectsJson()
            ? response()->json(['message' => $e->getMessage()], SymfonyResponse::HTTP_FORBIDDEN)
            : response()->view('errors.denied', ['message' => $e->getMessage()], SymfonyResponse::HTTP_FORBIDDEN));

        $exceptions->render(fn (TenantWriteRefused $e, Request $request) => $request->expectsJson()
            ? response()->json(['message' => $e->getMessage()], SymfonyResponse::HTTP_FORBIDDEN)
            : response()->view('errors.read-only', ['message' => $e->getMessage()], SymfonyResponse::HTTP_FORBIDDEN));
    })->create();
