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
use OpenTibbStack\Core\Tenancy\RequireTenant;
use Spatie\Multitenancy\Contracts\IsTenant;
use Symfony\Component\HttpFoundation\Response;

/**
 * Declares a practice surface: inside one practice, reached on that practice's
 * own address (Phase 2 deliverables 3 and 10, decision 0024 section 5, task
 * T10). Registered under the alias `ots.practice`.
 *
 * The mirror image of {@see CentralRoute}, and the fourth declaration. Until
 * this task OTS had three, and the handoff needed a fourth because none of them
 * fits a route that runs **on a practice host with nobody signed in**:
 *
 *  - `ots.public` enforces nothing at all, "and that is its whole job" —
 *    including no host rule, so the exchange would also answer on the central
 *    host and on every other practice. It also sits after `SubstituteBindings`
 *    in the middleware priority list, which `skeleton/README.md` already records
 *    as the thing that would reintroduce the 419-versus-404 difference for an
 *    `ots.public` POST on a practice host.
 *  - `ots.central` refuses on a practice host by design; its practice check runs
 *    first and its docblock explains why that ordering is load bearing.
 *  - `ots.can` needs a signed-in identity and a named permission, and the
 *    exchange is the request that creates the identity.
 *
 * `ots.tenant` ({@see RequireTenant}) has the right
 * host rule and is **not** a declaration: {@see RouteDeclarations} counts the
 * access aliases, so a route carrying only `ots.tenant` declares nothing and is
 * refused before its handler.
 *
 * ## Two modes, and the argument is validated
 *
 *  - `ots.practice` — a current practice, an identity, **and** a membership of
 *    that practice.
 *  - `ots.practice:guest` — a current practice; an identity is optional.
 *
 * One class and two modes rather than two aliases, for {@see CentralRoute}'s
 * reason: the host rule below is written once. The mode word is `guest`, the
 * same word that class uses, so there is one vocabulary and not two. A mode this
 * class does not offer is refused by {@see RouteDeclarations} and by the check
 * command, never read as one of the two; see
 * {@see DeclarationRefusal::UnknownPracticeMode}.
 *
 * ## The membership is part of the bare mode
 *
 * A signed-in identity is a central fact and says nothing about this practice.
 * Being signed in on `demo.ots.test` because a handoff put you there is not the
 * same as still belonging to `demo` — a membership can be revoked while a
 * session stands, and `AuthenticateSession` is not in the stack (task T17's
 * row). So the bare mode asks {@see TenantMembership}, which is the landlord-side
 * half task T7 already asks first, before any grant row in a tenant database is
 * read. A page that needs a permission declares `ots.can` and gets the
 * membership check as part of resolving the permission; a page that needs only
 * "you are in this practice" declares this and gets it here.
 *
 * It is deliberately not a permission. A landing page or a sign-out control
 * behind a permission is one that somebody whose role changed cannot reach,
 * which turns a role edit into a lockout.
 *
 * ## Every refusal is the neutral page, and none of them is a redirect
 *
 * No current practice, no identity, no membership: the same bytes an unknown
 * host gets from the global host gate. {@see RequirePermission} already settled
 * the no-identity case and the reason is the host rather than the missing route:
 * "a redirect here would tell a stranger that this subdomain resolves to a
 * practice. Reaching a practice from a central session is the handoff token
 * (task T10), not a redirect." This is that task, and it does not change its
 * mind.
 *
 * The practice check is **first**, always, and whatever the mode, so that a
 * practice path asked for on a central host, on another practice's host or on a
 * host nobody has heard of answers identically.
 *
 * ## Where it sits in the middleware priority list
 *
 * After {@see CentralRoute} and **before** `PreventRequestForgery`, pinned in
 * `bootstrap/app.php` and asserted by
 * `skeleton/tests/Architecture/MiddlewareOrderTest.php`, for task T9's reason: a
 * 419 on a practice host where an unknown host gives a 404 is an oracle. The
 * exchange POST is additionally exempt from the CSRF check — it is submitted by
 * a page the *central* host served, which cannot hold this host's token — and
 * what replaces it is the browser handle, which is a random value in this host's
 * own session and is what a CSRF token is (decision 0024 section 6).
 *
 * Internal (decision 0014 section 3). A route declares it by its alias.
 */
final class PracticeRoute
{
    /**
     * The alias the skeleton registers this middleware under.
     */
    public const string ALIAS = 'ots.practice';

    /**
     * An identity is optional on this route.
     */
    public const string GUEST_MODE = 'guest';

    /**
     * The modes the alias accepts, beside taking no argument at all.
     *
     * Read by {@see RouteDeclarations}, so that the vocabulary this middleware
     * enforces and the vocabulary the check command validates are one list.
     *
     * @return list<string>
     */
    public static function modes(): array
    {
        return [self::GUEST_MODE];
    }

    /**
     * @param  Closure(): (IsTenant)  $tenants  The configured tenant model, as a
     *                                          factory — the shape
     *                                          {@see CentralRoute} and
     *                                          `RequireTenant` both take it in:
     *                                          the binding is spatie's, made from
     *                                          `multitenancy.tenant_model` while
     *                                          the application boots.
     */
    public function __construct(
        private readonly Closure $tenants,
        private readonly TenantMembership $memberships,
        private readonly NeutralNotFound $notFound,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$modes): Response
    {
        $model = ($this->tenants)();

        // First, and whatever the mode: no practice is current, so this request
        // did not arrive on a practice's own address and learns nothing here.
        if (! $model::checkCurrent()) {
            return $this->notFound->response($request);
        }

        if (! $this->admits($request, $model::current(), $modes)) {
            return $this->notFound->response($request);
        }

        return $next($request);
    }

    /**
     * Whether this declaration admits this request, once the practice check has
     * passed.
     *
     * An unknown mode admits nobody: it is refused by `RouteDeclarations` before
     * this middleware is reached, and if a route is registered after the check
     * command last ran, the fail-closed reading here is the one that cannot be
     * used to reach a handler.
     *
     * @param  array<array-key, string>  $modes  The alias arguments, as the
     *                                           router splits them.
     */
    private function admits(Request $request, ?IsTenant $tenant, array $modes): bool
    {
        $named = array_map(trim(...), array_values($modes));

        if ($named === [self::GUEST_MODE]) {
            return true;
        }

        if ($named !== []) {
            return false;
        }

        // The bare alias: an identity, and a membership of this practice.
        return $this->belongsHere($request, $tenant);
    }

    /**
     * Whether the signed-in identity belongs to the current practice.
     *
     * The identity is the authenticated user and the practice is the one the
     * request was resolved to from the host (`Tenancy\ResolveTenant`). Neither is
     * read from the request body, a query parameter, a header or a cookie
     * (AGENTS.md rule 17).
     */
    private function belongsHere(Request $request, ?IsTenant $tenant): bool
    {
        $user = $request->user();

        if ($user === null) {
            return false;
        }

        $identityId = $user->getAuthIdentifier();

        // An identity is keyed by an auto-incrementing id. Anything else is a
        // user provider this declaration was not built for, and it denies rather
        // than guessing what the value means — the narrowing
        // {@see RequirePermission} already applies.
        if (! is_int($identityId) && ! (is_string($identityId) && ctype_digit($identityId))) {
            return false;
        }

        $tenantId = TenantKey::of($tenant);

        if ($tenantId === null) {
            return false;
        }

        return $this->memberships->exists((int) $identityId, $tenantId);
    }
}
