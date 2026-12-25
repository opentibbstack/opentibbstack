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
use OpenTibbStack\Core\Exceptions\AccessDenied;
use OpenTibbStack\Core\Tenancy\NeutralNotFound;
use Spatie\Multitenancy\Contracts\IsTenant;
use Symfony\Component\HttpFoundation\Response;

/**
 * Declares that a route needs one named permission in the current practice
 * (Phase 2 deliverable 10, task T7). Registered under the alias `ots.can`.
 *
 * `Route::get('/roles', …)->middleware('ots.can:core.roles.view')`.
 *
 * ## Exactly one name
 *
 * Not a list. One route, one permission: a combining rule — any of them, or all
 * of them — is a requirement no task has set, and a screen that genuinely needs
 * two is a screen whose task can say which reading it meant. A comma list or a
 * bare `ots.can` is refused by the check command and by
 * {@see RefuseUndeclaredRoutes} before this middleware is reached; the guard
 * here is the second lock on the same door, for a route registered after the
 * check command last ran.
 *
 * ## Three refusals, and only one of them is a 403
 *
 *  - **No identity** — the neutral not-found page, and it stays the neutral page
 *    now that task T9 has shipped a sign-in screen. `CentralRoute` redirects its
 *    own no-identity case; this one does not, and the reason is the host rather
 *    than the missing route: an `ots.can` route only ever matches on a practice
 *    subdomain, so a redirect here would tell a stranger that this subdomain
 *    resolves to a practice. Reaching a practice from a central session is the
 *    handoff token (task T10), not a redirect.
 *  - **No current tenant** — the neutral not-found page, and **nothing is
 *    read**. A tenant permission has no meaning outside a practice, and
 *    resolving one with no tenant current would put a tenant model on whatever
 *    connection happens to be configured. The refusal comes before the question.
 *  - **Signed in, in this practice, short the permission** — 403, through the
 *    published {@see AccessDenied}. See that class for why this one case is
 *    answered honestly.
 *
 * ## The check is on the server, and the answer comes from the server
 *
 * The identity is the authenticated user and the tenant is the one the request
 * was resolved to (`ResolveTenant`, from the host). Neither is read from the
 * request body, a query parameter, a header or a cookie (AGENTS.md rule 17), and
 * hiding a link is not one of the things this class does (rule 16).
 *
 * Internal (decision 0014 section 3). A route declares it by its alias.
 */
final class RequirePermission
{
    /**
     * The alias the skeleton registers this middleware under.
     */
    public const string ALIAS = 'ots.can';

    /**
     * @param  Closure(): (IsTenant)  $tenants  The configured tenant model, as a
     *                                          factory — the shape
     *                                          `RequireTenant` takes it in.
     */
    public function __construct(
        private readonly Closure $tenants,
        private readonly TenantPermissions $permissions,
        private readonly NeutralNotFound $notFound,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     *
     * @throws AccessDenied when the identity holds no such permission here.
     * @throws RouteDeclarationInvalid when the alias carries no name or several.
     */
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $permission = $this->onePermission($request, $permissions);

        $user = $request->user();

        if ($user === null) {
            return $this->notFound->response($request);
        }

        $identityId = $user->getAuthIdentifier();

        // An identity is keyed by an auto-incrementing id. Anything else is a
        // user provider this gate was not built for, and it denies rather than
        // guessing what the value means.
        if (! is_int($identityId) && ! (is_string($identityId) && ctype_digit($identityId))) {
            return $this->notFound->response($request);
        }

        $model = ($this->tenants)();

        if (! $model::checkCurrent()) {
            return $this->notFound->response($request);
        }

        $tenantId = TenantKey::of($model::current());

        if ($tenantId === null) {
            return $this->notFound->response($request);
        }

        if (! $this->permissions->allows((int) $identityId, $tenantId, $permission)) {
            throw AccessDenied::permission($permission);
        }

        return $next($request);
    }

    /**
     * The one permission this declaration names, or a refusal.
     *
     * @param  array<array-key, string>  $permissions  The alias arguments, as
     *                                                 the router splits them.
     *
     * @throws RouteDeclarationInvalid
     */
    private function onePermission(Request $request, array $permissions): string
    {
        $named = array_values(array_filter(
            array_map(trim(...), $permissions),
            static fn (string $name): bool => $name !== '',
        ));

        if ($named === []) {
            throw RouteDeclarationInvalid::route(
                DeclarationRefusal::PermissionNameMissing,
                $request->method(),
                $request->path(),
            );
        }

        if (count($named) > 1) {
            throw RouteDeclarationInvalid::route(
                DeclarationRefusal::SeveralPermissionNames,
                $request->method(),
                $request->path(),
            );
        }

        return $named[0];
    }
}
