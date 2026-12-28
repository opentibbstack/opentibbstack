<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use OpenTibbStack\Core\Models\Landlord\Identity;
use OpenTibbStack\Core\Tenancy\NeutralNotFound;
use Symfony\Component\HttpFoundation\Response;

/**
 * A route that needs a recent second factor (Phase 2 deliverable 13, decision
 * 0026 section 13, task T17 PR B). Registered under the alias `ots.recent`.
 *
 * ## It is not an access declaration
 *
 * `Access\RouteDeclarations` counts four aliases and this is not one, so a route
 * carrying it still declares exactly one access rule and the pinned route table
 * is unchanged. The pattern is {@see RequirePasskeys}', with
 * {@see EnforceSessionLifetime}'s one difference: this alias **is** in the
 * middleware priority list, because the list is what Laravel's
 * `SortedMiddleware` sorts a route's middleware by, and an alias left out of it
 * lands after every prioritised entry — which `RequirePasskeys` relies on and
 * this must not.
 *
 * ## Where it sits, and why that is exact
 *
 * Immediately after `Access\RequirePermission` and immediately before
 * `PreventRequestForgery`:
 *
 *  - **after {@see EnforceSessionLifetime}**, which is not negotiable: that gate
 *    ends a dead session and replaces the request's user resolver, and asking a
 *    session that is already over to prove itself again is asking the wrong
 *    question;
 *  - **after `Access\CentralRoute` and `Access\RequirePermission`**, because
 *    somebody who holds no identity, or who holds it but not the permission, must
 *    meet that declaration's own answer. Asking somebody to fetch a security key
 *    for an action they can never perform is a worse page and a disclosure: the
 *    prompt says "this route exists and you may use it", which
 *    `Exceptions\AccessDenied`'s 403 does not say of a route the person has no
 *    permission on;
 *  - **before `PreventRequestForgery`**, keeping task T9's rule that everything
 *    refusing a request on a server-resolved fact answers ahead of the CSRF
 *    check. This middleware writes nothing, reads only the session and a user the
 *    guard has already resolved, and a forged cross-site POST that reaches it is
 *    answered with a redirect and never executed.
 *
 * ## 303, and 403 rather than 401
 *
 * `303 See Other` for the reason {@see SessionEnded} gives: the request being
 * answered may be a POST, 303 tells every browser to follow it with a GET, and a
 * 302 is permitted to repeat the method against a page that does not accept one.
 *
 * A request that expects JSON gets **403**, not `SessionEnded`'s 401. The
 * distinction is the whole point: there, nobody is authenticated any more and a
 * client should discard what it holds; here the session is entirely valid and the
 * person **is** authenticated, and only a recent proof is missing. 403 is the
 * status this platform already answers "signed in, and refused" with
 * (`Exceptions\AccessDenied`).
 *
 * ## The way back carries nothing
 *
 * The redirect target is the bare path of `GET /re-authenticate`, generated as a
 * relative URL so it stays on the host the request arrived on. There is no
 * `?next=`, no action name and no cause — decision 0022's rule for the sign-in
 * redirect and decision 0026 section 4's for the session-ended page, kept. **A
 * POST that was stopped is never replayed**: its body is discarded, the person
 * confirms, lands on `/account` and presses the button again. Keeping the body
 * across a credential prompt would put whatever was being submitted into the
 * session store for a window the person may abandon, and would make the second
 * execution of a sensitive action something nobody pressed a button for.
 *
 * ## Fail closed
 *
 * No identity, or a user this gate was not built for, is the neutral not-found
 * page rather than the prompt. Both are unreachable behind the declarations that
 * run first, and the fail-closed reading is the one that cannot be used to reach
 * a handler. So is a missing `/re-authenticate` route: an application may have
 * replaced the page, and a redirect to a route that does not exist is a 500
 * dressed as a courtesy (`Access\CentralRoute`'s rule).
 *
 * Internal (decision 0014 section 3). A route declares it by its alias.
 */
final readonly class RequireRecentFactor
{
    /**
     * The alias the skeleton registers this middleware under.
     */
    public const string ALIAS = 'ots.recent';

    /**
     * The one sentence, for every cause.
     *
     * It names no action, no account and no credential. The page carries the same
     * words, written out in the Blade, because the application layer may not name
     * a core internal (decision 0014 section 4) and the sentence is not on a
     * published contract; the two are kept in step by a test, exactly as
     * `SessionEnded::MESSAGE` and `auth/session-ended.blade.php` are.
     */
    public const string MESSAGE = 'Please confirm it is you before you continue.';

    /**
     * The route the browser is sent to.
     */
    public const string ROUTE = 'ots.re-authenticate';

    /**
     * @param  Closure(): ?string  $url  The page's path, as a relative URL so the
     *                                   redirect stays on the host the request
     *                                   arrived on, or null when no such route is
     *                                   registered.
     */
    public function __construct(
        private RecentFactor $recent,
        private NeutralNotFound $notFound,
        private Closure $url,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof Identity) {
            // Nobody signed in, or a user provider this gate was not built for.
            // Unreachable behind `ots.central`, and `config/auth.php` pins the
            // model; it denies rather than guessing what the value means.
            return $this->notFound->response($request);
        }

        $identityId = $user->getKey();

        if (! is_int($identityId) || ! $this->recent->isRecentFor($identityId)) {
            return $this->prompt($request);
        }

        return $next($request);
    }

    /**
     * Ask this request to confirm, in whichever shape it can read.
     */
    private function prompt(Request $request): Response
    {
        if ($request->expectsJson()) {
            return new JsonResponse(
                ['message' => self::MESSAGE],
                Response::HTTP_FORBIDDEN,
                ['Cache-Control' => 'no-store, private'],
            );
        }

        $path = ($this->url)();

        if ($path === null) {
            return $this->notFound->response($request);
        }

        return new RedirectResponse(
            $path,
            Response::HTTP_SEE_OTHER,
            ['Cache-Control' => 'no-store, private'],
        );
    }
}
