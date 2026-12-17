<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use OpenTibbStack\Core\Exceptions\TenantLookupUnavailable;
use OpenTibbStack\Core\Exceptions\TenantWriteRefused;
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

        $middleware->alias([RequireTenant::ALIAS => RequireTenant::class]);

        $middleware->prependToPriorityList(before: StartSession::class, prepend: RequireTenant::class);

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
        $exceptions->render(fn (TenantWriteRefused $e, Request $request) => $request->expectsJson()
            ? response()->json(['message' => $e->getMessage()], SymfonyResponse::HTTP_FORBIDDEN)
            : response()->view('errors.read-only', ['message' => $e->getMessage()], SymfonyResponse::HTTP_FORBIDDEN));
    })->create();
