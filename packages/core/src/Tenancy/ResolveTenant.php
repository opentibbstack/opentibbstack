<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The host gate: one rule for every route and every environment (Phase 1
 * deliverable 2, task T5).
 *
 * A request is served only if its Host header is either
 *
 *  - exactly the central host, which holds no tenant and serves the central
 *    side, or
 *  - a host that resolves to a tenant, which is then made current.
 *
 * Anything else — an unknown subdomain, a reserved one, a malformed one,
 * several labels below the central domain, a host outside the central domain,
 * no Host header at all — gets the neutral not-found page, on every path, in
 * every environment.
 *
 * ## Why the gate is here and not on the tenant routes
 *
 * This middleware is prepended to the global stack, so it answers before
 * routing, before the session starts, before a cookie is queued and before CSRF.
 * A stranger on an unknown host therefore costs one indexed query and gets one
 * flat page: no session file, no cookie, no route match, no view of the central
 * application. Putting the rule on the tenant route group instead would leave
 * every central route answering on every host below the wildcard certificate,
 * which is how a tenant-looking host ends up serving the platform's own pages.
 *
 * Laravel's trusted-hosts setting cannot do this job. It is middleware, so it
 * runs after the boot-time tenant determination, and it switches itself off in
 * the `local` environment and under the test runner, which is exactly where a
 * rule that is supposed to hold everywhere would silently stop holding.
 *
 * ## The one exemption: /up
 *
 * The health endpoint answers on any host. It is what a load balancer, a
 * deployment script and an uptime check call, and it has to answer before DNS,
 * the central domain setting or the tenants table are necessarily right —
 * otherwise a misconfiguration that this middleware is designed to report shows
 * up as "the whole application is down" with no way to tell the two apart.
 *
 * The exemption is the exact path and nothing else: `/up/x` and `/UP` are not
 * exempt, so no prefix match can be grown into a way around the gate. The
 * endpoint reads no tenant data; it is Laravel's own health route.
 *
 * ## Resolution happens once
 *
 * The finder memoises its answer on the request, so when spatie's boot-time
 * determination has already run — which it does for a web request, but not for
 * a console process, including the test runner — this middleware reuses that
 * answer instead of asking the database again. A tenant is made current only if
 * it is not current already, so the switch-tenant tasks and their events run
 * once per request.
 *
 * Internal (decision 0014 section 3).
 */
final class ResolveTenant
{
    /**
     * The one path served on any host. Matched exactly, without a leading
     * slash, because that is the form Request::path() returns.
     */
    public const string HEALTH_PATH = 'up';

    public function __construct(
        private readonly CentralDomain $centralDomain,
        private readonly SubdomainTenantFinder $finder,
        private readonly NeutralNotFound $notFound,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->path() === self::HEALTH_PATH) {
            return $next($request);
        }

        $host = CentralDomain::hostFromHeader((string) $request->headers->get('host', ''));

        if ($this->centralDomain->isCentralHost($host)) {
            return $next($request);
        }

        $tenant = $this->finder->findForRequest($request);

        if ($tenant === null) {
            return $this->notFound->response($request);
        }

        if (! $tenant->isCurrent()) {
            $tenant->makeCurrent();
        }

        return $next($request);
    }
}
