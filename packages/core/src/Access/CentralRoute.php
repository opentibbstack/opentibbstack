<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Access;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use OpenTibbStack\Core\Identity\PendingSecondFactor;
use OpenTibbStack\Core\Tenancy\NeutralNotFound;
use Spatie\Multitenancy\Contracts\IsTenant;
use Symfony\Component\HttpFoundation\Response;

/**
 * Declares a central surface: not inside a practice, and — unless the
 * declaration says `guest` — signed in (Phase 2 deliverable 10, tasks T7 and
 * T9). Registered under the alias `ots.central`.
 *
 * This is the declaration for the screens decision 0004 puts on the central
 * domain and not on a subdomain: the sign-in screen (deliverable 3, task T9),
 * the tenant picker (deliverable 4), the handoff exchange (deliverable 3) and
 * the platform-admin surfaces that belong to no one practice.
 *
 * ## Three modes, and the argument is validated
 *
 *  - `ots.central` — an identity, and no current practice.
 *  - `ots.central:guest` — no current practice; an identity is optional.
 *  - `ots.central:pending` — no current practice; this session holds a verified
 *    password that is still waiting for its second factor (task T12).
 *
 * `guest` exists because the sign-in screen is a central surface that by
 * definition has no identity yet, and `ots.public` could not serve it:
 * {@see PublicRoute} enforces nothing at all, including no host rule, so a
 * sign-in page declared public would also answer on every practice subdomain.
 *
 * `pending` exists because the second-factor screens are narrower than either:
 * `guest` would serve them to every stranger who can reach the host, and the
 * bare mode asks for an identity that deliberately does not exist yet — nothing
 * calls `Auth::login()` until task T14. It is a mode on this class rather than a
 * fourth alias so that the host rule below, whose ordering is load bearing, is
 * written once. What "pending" means, including how long it lasts, is
 * {@see PendingSecondFactor}'s and not this class's: a stale pending state is
 * not pending, and this middleware does not need to know why.
 *
 * A mode this class does not offer is refused by {@see RouteDeclarations} and
 * by the check command, never read as one of the two. See
 * {@see DeclarationRefusal::UnknownCentralMode} for why neither guess is safe.
 *
 * ## The order of the two checks is load bearing
 *
 * The practice check comes **first**, and that is the whole reason this class
 * can redirect at all. A central path reached on a practice subdomain is
 * answered with the neutral not-found page whether or not anybody is signed in:
 * serving it there would put a cross-practice surface behind one practice's
 * hostname (the tenant picker lists every practice a person belongs to), and it
 * is the mirror image of `RequireTenant`, which refuses a tenant route on the
 * central host.
 *
 * Until task T9 the identity check ran first, which was harmless while both
 * answers were the same neutral page. It stopped being harmless the moment the
 * no-identity answer became a redirect: an anonymous request to a central path
 * on `demo.ots.test` would have been redirected to the sign-in screen, which
 * tells a stranger that `demo` resolves to a practice — exactly the oracle
 * `NeutralNotFound` exists to prevent.
 *
 * ## No identity is a redirect, and this is the only refusal that is
 *
 * A person on a central screen with no session is sent to the sign-in screen
 * (302), and so is a person on a `pending` screen whose session holds no pending
 * second factor or holds a stale one. All three answer identically: a stranger
 * must not learn from the answer whether the session they are carrying ever had
 * a password accepted. Task T7 answered this with the neutral page and said why — "there is no
 * sign-in route to redirect to until task T9, and a redirect to a route that
 * does not exist is a 500 dressed as a courtesy" — and T9 is the task that
 * builds the route.
 *
 * The target is the bare path, generated as a relative URL, so the redirect
 * stays on the host the request arrived on: every central host serves the
 * sign-in screen, and sending a person from one central host to another would
 * move their session cookie, which is host-only (see the `session.domain`
 * refusal in `CoreServiceProvider`). There is no intended-URL parameter and no
 * `?next=`: a redirect target in a URL is a redirect target somebody can
 * tamper with, and restoring where a person was going is a convenience no
 * deliverable asks for.
 *
 * `RequirePermission` deliberately keeps the neutral page for its own
 * no-identity case, because an `ots.can` route only ever matches on a practice
 * subdomain.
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
     * An identity is optional on this route.
     */
    public const string GUEST_MODE = 'guest';

    /**
     * This route is served to a session waiting for its second factor, and to
     * nobody else (task T12).
     */
    public const string PENDING_MODE = 'pending';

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
        return [self::GUEST_MODE, self::PENDING_MODE];
    }

    /**
     * The route name the no-identity refusal redirects to (task T9).
     */
    public const string SIGN_IN_ROUTE = 'ots.sign-in';

    /**
     * @param  Closure(): (IsTenant)  $tenants  The configured tenant model, as a
     *                                          factory — the shape
     *                                          `RequireTenant` takes it in, and
     *                                          for the same reason: the binding
     *                                          is spatie's, made from
     *                                          `multitenancy.tenant_model` while
     *                                          the application boots.
     * @param  Closure(): ?string  $signInUrl  The sign-in path, as a relative
     *                                         URL so the redirect stays on the
     *                                         host the request arrived on, or
     *                                         null when no such route is
     *                                         registered — an application may
     *                                         have replaced the sign-in screen,
     *                                         and a missing route must fail
     *                                         closed to the neutral page rather
     *                                         than throw out of middleware.
     */
    public function __construct(
        private readonly Closure $tenants,
        private readonly NeutralNotFound $notFound,
        private readonly Closure $signInUrl,
        private readonly PendingSecondFactor $pending,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$modes): Response
    {
        $model = ($this->tenants)();

        // First, and see the class docblock: a practice is current, so this
        // request arrived on a practice's own address and learns nothing here.
        if ($model::checkCurrent()) {
            return $this->notFound->response($request);
        }

        if (! $this->admits($request, $modes)) {
            return $this->redirectToSignIn($request);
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
    private function admits(Request $request, array $modes): bool
    {
        $named = array_map(trim(...), array_values($modes));

        // No argument: an identity, which is what the bare alias has always
        // meant.
        if ($named === []) {
            return $request->user() !== null;
        }

        if ($named === [self::GUEST_MODE]) {
            return true;
        }

        if ($named === [self::PENDING_MODE]) {
            // Deliberately not "pending **or** signed in". Nothing signs anybody
            // in before task T14, and a route that admitted both would be a
            // route whose rule changed meaning the day something did.
            return $this->pending->isPending();
        }

        return false;
    }

    /**
     * Send a person with no session to the sign-in screen.
     *
     * A request that asks for JSON is not sent anywhere: a redirect to an HTML
     * form is not an answer an API client can use, and 401 would be a second
     * shape of refusal for a case the neutral page already covers byte for byte.
     */
    private function redirectToSignIn(Request $request): Response
    {
        $url = ($this->signInUrl)();

        if ($request->expectsJson() || $url === null) {
            return $this->notFound->response($request);
        }

        return new RedirectResponse($url);
    }
}
