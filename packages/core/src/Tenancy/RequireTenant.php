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
use Spatie\Multitenancy\Contracts\IsTenant;
use Symfony\Component\HttpFoundation\Response;

/**
 * Declares that a route group needs a current tenant (Phase 1 deliverable 2,
 * task T5). Registered under the alias `ots.tenant`.
 *
 * The host gate in ResolveTenant has already refused every host that holds no
 * tenant, so by the time a request reaches here the only case left is a
 * tenant-only route reached on the central host. That is the case this
 * middleware exists for, and it is answered with the same neutral page as every
 * other cause: whether a path exists on the tenant side is not something the
 * central host tells a stranger.
 *
 * ## Not spatie's NeedsTenant
 *
 * Spatie ships `NeedsTenant`, which throws NoCurrentTenant. Two differences
 * matter:
 *
 *  - It throws. A tenant-only path requested on the central host is an ordinary
 *    event on a public platform, and it must not cost an exception, a stack
 *    trace and a log line every time a crawler finds one.
 *  - Its hook for replacing the response, handleInvalidRequest(), takes no
 *    request, so a subclass cannot honour an Accept header without widening a
 *    parent signature.
 *
 * NoCurrentTenant is still mapped to the same neutral page in the exception
 * renderer, so vendor code or application code that throws it cannot produce a
 * second, different not-found answer.
 *
 * ## Order
 *
 * This middleware is registered ahead of StartSession in the middleware
 * priority list, so a refusal never starts a session and never sets a cookie.
 * The priority list, not the order a route group happens to declare, is what
 * Laravel sorts a route's middleware by, which is why the guarantee is pinned
 * there rather than in each group.
 *
 * Internal (decision 0014 section 3). A route declares it by its alias.
 */
final class RequireTenant
{
    /**
     * The alias the skeleton registers this middleware under.
     */
    public const string ALIAS = 'ots.tenant';

    /**
     * @param  Closure(): (IsTenant)  $tenants  The configured tenant model, as
     *                                          a factory: the binding is
     *                                          spatie's, made from
     *                                          `multitenancy.tenant_model`
     *                                          while the application boots.
     */
    public function __construct(
        private readonly Closure $tenants,
        private readonly NeutralNotFound $notFound,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $model = ($this->tenants)();

        if (! $model::checkCurrent()) {
            return $this->notFound->response($request);
        }

        return $next($request);
    }
}
