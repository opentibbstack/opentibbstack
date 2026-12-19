<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Access;

use Closure;
use Illuminate\Http\Request;
use OpenTibbStack\Core\Tenancy\NeutralNotFound;
use Spatie\Multitenancy\Contracts\IsTenant;
use Symfony\Component\HttpFoundation\Response;

/**
 * Declares a central surface: signed in, and not inside a practice (Phase 2
 * deliverable 10, task T7). Registered under the alias `ots.central`.
 *
 * This is the declaration for the screens decision 0004 puts on the central
 * domain and not on a subdomain: the tenant picker (deliverable 4), the handoff
 * exchange (deliverable 3), and the platform-admin surfaces that belong to no
 * one practice. None of those exist yet — they are tasks T9 and later — so in
 * task T7 the alias is declared, enforced and proved on probe routes, and no
 * shipped route carries it.
 *
 * ## Both halves are refused, and both with the neutral page
 *
 * **No identity**: a central screen that is not public needs a person. There is
 * no sign-in route to redirect to until task T9, and a redirect to a route that
 * does not exist is a 500 dressed as a courtesy, so the answer is the neutral
 * not-found page. Task T9 owns turning this into a redirect.
 *
 * **A current tenant**: a central screen reached on a practice subdomain is
 * refused rather than served. `ResolveTenant` has already decided the host is
 * one of the central hosts or resolves to a tenant; if a tenant is current, this
 * request arrived on a practice's own address, where a central screen has no
 * business answering. Serving it there would put a cross-practice surface — the
 * tenant picker lists every practice a person belongs to — behind one practice's
 * hostname, and it is the mirror image of `RequireTenant`, which refuses a
 * tenant route on the central host.
 *
 * Both answers are the same neutral page, for the reason `NeutralNotFound` gives
 * in full: a different answer per cause is an oracle. A stranger probing a
 * subdomain for central paths learns nothing from either.
 *
 * Internal (decision 0014 section 3). A route declares it by its alias.
 */
final class CentralRoute
{
    /**
     * The alias the skeleton registers this middleware under.
     */
    public const string ALIAS = 'ots.central';

    /**
     * @param  Closure(): (IsTenant)  $tenants  The configured tenant model, as a
     *                                          factory — the shape
     *                                          `RequireTenant` takes it in, and
     *                                          for the same reason: the binding
     *                                          is spatie's, made from
     *                                          `multitenancy.tenant_model` while
     *                                          the application boots.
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
        if ($request->user() === null) {
            return $this->notFound->response($request);
        }

        $model = ($this->tenants)();

        if ($model::checkCurrent()) {
            return $this->notFound->response($request);
        }

        return $next($request);
    }
}
