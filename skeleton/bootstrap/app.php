<?php

declare(strict_types=1);

use App\Exceptions\HandoffRefused;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use OpenTibbStack\Core\Access\CentralRoute;
use OpenTibbStack\Core\Access\PracticeRoute;
use OpenTibbStack\Core\Access\PublicRoute;
use OpenTibbStack\Core\Access\RequirePermission;
use OpenTibbStack\Core\Access\RouteDeclarationInvalid;
use OpenTibbStack\Core\Exceptions\AccessDenied;
use OpenTibbStack\Core\Exceptions\TenantLookupUnavailable;
use OpenTibbStack\Core\Exceptions\TenantWriteRefused;
use OpenTibbStack\Core\Identity\EnforceSessionLifetime;
use OpenTibbStack\Core\Identity\LoginLimitUnavailable;
use OpenTibbStack\Core\Identity\LoginThrottled;
use OpenTibbStack\Core\Identity\ReAuthenticationUnavailable;
use OpenTibbStack\Core\Identity\RequirePasskeys;
use OpenTibbStack\Core\Identity\RequireRecentFactor;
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
| Phase 2 task T7 adds the access declarations to the same alias list:
| ots.public, ots.central and ots.can:<permission>, joined by ots.practice in
| task T10. Every route declares exactly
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
            // The fourth access declaration (Phase 2 task T10): a current
            // practice, and — unless the declaration says `guest` — an identity
            // that belongs to it. It exists because the handoff exchange runs on
            // a practice host with nobody signed in, and none of the three above
            // can carry such a route; see PracticeRoute for each reason.
            PracticeRoute::ALIAS => PracticeRoute::class,
            RequirePermission::ALIAS => RequirePermission::class,
            // Not an access declaration either (Phase 2 task T17, decision 0026
            // section 5): RouteDeclarations counts only the four aliases above,
            // so a route carrying this one still declares exactly one rule. It
            // is appended to the web group below rather than declared per route,
            // because a session's life is not a per-route decision — see the
            // ordering comment for where it sits and why.
            EnforceSessionLifetime::ALIAS => EnforceSessionLifetime::class,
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

            // A route that needs a recent second factor (Phase 2 deliverable 13,
            // decision 0026 section 13, task T17 PR B). Not an access declaration
            // either: RouteDeclarations counts only the four aliases above, so a
            // route carrying this still declares exactly one rule and the pinned
            // route table does not change.
            //
            // Unlike ots.passkeys it *is* in the priority list below, because it
            // has to answer after the declarations and the permission check and
            // before the CSRF check, and the list is what Laravel sorts a route's
            // middleware by.
            RequireRecentFactor::ALIAS => RequireRecentFactor::class,
        ]);

        $middleware->prependToPriorityList(before: StartSession::class, prepend: RequireTenant::class);

        // The declarations run after the session has started, because three
        // of them read the authenticated user and a check that runs before the
        // session exists would read nobody and refuse everybody.
        //
        // The three that refuse — ots.central, ots.practice and ots.can — run
        // *before* the CSRF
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
        // The session gate (Phase 2 deliverable 13, task T17, decision 0026
        // section 5). It is in the web group so that it answers on every route,
        // including the ots.public ones, and it is pinned here so that it answers
        // *first* among everything that runs after the session has started:
        //
        //  - after StartSession, because a gate that ran before the session
        //    exists would read nothing. That is also why it is a group middleware
        //    and not a global one — ResolveTenant is global precisely so that it
        //    runs before the session;
        //  - before the three refusing declarations, because all three read the
        //    authenticated user and a dead session must not reach a check that
        //    would admit it;
        //  - before PreventRequestForgery, for task T9's reason: a 419 a dead
        //    session could reach on a practice host, where an unknown host gives
        //    the neutral 404, is the oracle NeutralNotFound exists to prevent.
        //
        // Ending a session does not by itself refuse the request. A route whose
        // declaration admits somebody with no identity carries on as a stranger,
        // so a stored session from yesterday cannot stop a browser starting the
        // handoff this morning; only a route that needs an identity is answered
        // with the session-ended page.
        $middleware->web(append: [EnforceSessionLifetime::class]);

        $middleware->appendToPriorityList(
            after: ShareErrorsFromSession::class,
            append: EnforceSessionLifetime::class,
        );
        $middleware->appendToPriorityList(after: EnforceSessionLifetime::class, append: CentralRoute::class);
        $middleware->appendToPriorityList(after: CentralRoute::class, append: PracticeRoute::class);
        $middleware->appendToPriorityList(after: PracticeRoute::class, append: RequirePermission::class);
        $middleware->appendToPriorityList(after: RequirePermission::class, append: PreventRequestForgery::class);

        // The recent-factor gate (Phase 2 deliverable 13, task T17 PR B, decision
        // 0026 section 13). Spliced in immediately after RequirePermission, which
        // puts it immediately before the PreventRequestForgery entry the line
        // above has just placed there — so this adds a line rather than editing
        // one, and the ordering rule the comment above states is unchanged.
        //
        //  - after the three refusing declarations, because somebody who holds no
        //    identity, or holds it but not the permission, must meet that
        //    declaration's own answer. A prompt to confirm says "this route exists
        //    and you may use it", which AccessDenied's 403 does not say of a route
        //    the person has no permission on;
        //  - before PreventRequestForgery, for the reason every server-resolved
        //    refusal above it answers first. It writes nothing and reads only the
        //    session and a user the guard has already resolved, so a forged
        //    cross-site POST that reaches it is redirected and never executed.
        $middleware->appendToPriorityList(
            after: RequirePermission::class,
            append: RequireRecentFactor::class,
        );

        $middleware->appendToPriorityList(after: SubstituteBindings::class, append: PublicRoute::class);

        // The handoff exchange is the one path in OTS exempt from the CSRF check
        // (Phase 2 task T10, decision 0024 section 6), and it has to be: the form
        // is served by the *central* host, which cannot read the practice host's
        // CSRF token and must never be able to — the two sessions are host-only
        // (Tenancy\SessionCookieScope). What replaces it is the browser handle,
        // which is a random value in the practice host's own session, bound to a
        // token that is single use and dead in a minute. That is what a CSRF
        // token is, plus three properties a CSRF token does not have.
        //
        // The exemption also means no 419 is reachable on that path at all, with
        // a token, without one or with a wrong one — which is what keeps the
        // answer on a practice host byte-identical to the answer on a host the
        // platform has never heard of (the oracle task T9 closed). Every refusal
        // there is the neutral not-found page, except a browser holding a live
        // handle, which is redirected to the central host it came from.
        //
        // It is set here rather than with ->withoutMiddleware() on the route, so
        // that the whole exemption is one line next to the ordering comment
        // above, and tests/Architecture/CsrfExemptionTest.php pins the list to
        // exactly this one path. RouteDeclarations is unaffected: it subtracts
        // only declaration aliases found in a route's excluded middleware, and
        // PreventRequestForgery is not one, so the route still declares exactly
        // one access rule.
        //
        // The path matches on every host, including the central one. A POST to
        // it there is refused by PracticeRoute's first check — no current
        // practice — before CSRF would have run in any case.
        $middleware->validateCsrfTokens(except: ['practice/enter']);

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

        // A handoff exchange from a browser holding no live handle (Phase 2 task
        // T10, decision 0024 section 6). The same neutral page, through the same
        // call the host gate makes, because the application layer may not name a
        // core internal (decision 0014 section 4) and this file is the one place
        // on the reviewed list that may.
        //
        // Status and body are identical to an unknown host's by construction.
        // The **headers** are not quite: this refusal happens inside the routed
        // request, after StartSession, so the response also carries the session
        // and XSRF cookies, and an unknown host — refused by the global gate
        // before the session starts — carries none. The cookies are deliberately
        // not stripped: a response that quietly dropped them would be a second
        // code path keeping two answers in step, and the difference tells a
        // stranger only that a session was started, which `GET /` (declared
        // ots.public) and `GET /practice/enter` already say on every practice
        // host. `tests/Feature/Identity/HandoffNeutralBytesTest.php` asserts
        // every other header and the bytes equal, and names the difference.
        //
        // No Referrer-Policy is added here. The other four legs send
        // `no-referrer` because they carry a handle or a token; this page carries
        // nothing, and a header the neutral page sent on one host and not another
        // would be the oracle the page exists to prevent.
        $exceptions->dontReport(HandoffRefused::class);

        $exceptions->render(
            fn (HandoffRefused $e, Request $request) => app(NeutralNotFound::class)->response($request),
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

        // An attempt refused because a wait is in force (Phase 2 deliverable 14,
        // decision 0027, task T18). One answer for every sign-in surface and for
        // every kind of address: one that holds an account, one that holds none
        // and a value that is not an address at all are keyed the same way, so a
        // status of its own tells a stranger nothing it did not already know. A
        // 429 reachable only for a real account would be the enumeration oracle
        // the single refusal sentence exists to close; a 429 reachable for all
        // three is not.
        //
        // 429 rather than the surface's own 422, because the request was not
        // refused on its content: nothing about it was read. `Retry-After` carries
        // what a client needs and is identical whatever the address.
        //
        // It is deliberately never reported: a wait firing is the mechanism
        // working, and a stranger with a script could otherwise fill the
        // application log by asking for it.
        $exceptions->dontReport(LoginThrottled::class);

        $exceptions->render(function (LoginThrottled $e, Request $request): SymfonyResponse {
            $response = $request->expectsJson()
                // The flag, beside the sentence, because the passkey script may
                // never render a response body: it picks one of the page's own
                // sentences, and this is what tells it which.
                ? response()->json(
                    ['message' => $e->getMessage(), LoginThrottled::JSON_FLAG => true],
                    SymfonyResponse::HTTP_TOO_MANY_REQUESTS,
                )
                : response()->view(
                    'errors.throttled',
                    ['message' => $e->getMessage()],
                    SymfonyResponse::HTTP_TOO_MANY_REQUESTS,
                );

            return $response->header('Retry-After', (string) $e->retryAfterSeconds);
        });

        // An attempt that could not be counted at all (Phase 2 deliverable 14,
        // task T18). The same 503 page a sign-in that could not be audited gets,
        // and for the same reason: the honest outcome is that nothing happened.
        // Failing open was refused — a platform that stopped counting when its
        // cache went away would turn one restarted Redis into an unlimited
        // guessing surface against every account at once.
        //
        // A separate exception from SignInUnavailable so that core has one answer
        // for every surface, including `POST /re-authenticate`, where that
        // exception's sentence would be false.
        //
        // It is not reported, and that is a rule 11 decision rather than a
        // preference: `report()` logs the exception object and Laravel's formatter
        // writes its stack trace, which on this path runs through
        // `VerifyCredentials::verify()` and carries the typed email address as a
        // truncated argument. The operator's copy is already written, as one line
        // naming the class of the failure or the name of the setting and nothing
        // else — see `Identity\AttemptCounter` and `Identity\LoginGuard`.
        $exceptions->dontReport(LoginLimitUnavailable::class);

        $exceptions->render(fn (LoginLimitUnavailable $e, Request $request) => $request->expectsJson()
            ? response()->json(['message' => $e->getMessage()], SymfonyResponse::HTTP_SERVICE_UNAVAILABLE)
            : response()->view(
                'errors.unavailable',
                ['message' => $e->getMessage()],
                SymfonyResponse::HTTP_SERVICE_UNAVAILABLE,
            ));

        // The same shape for a re-authentication that could not be recorded
        // (Phase 2 deliverable 13, task T17 PR B). A separate exception and not
        // SignInUnavailable, whose sentence says signing in is unavailable: that
        // is false for somebody who is already signed in and reading it from a
        // page inside the platform, and it would send them to retype a factor
        // that was correct.
        $exceptions->render(fn (ReAuthenticationUnavailable $e, Request $request) => $request->expectsJson()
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
