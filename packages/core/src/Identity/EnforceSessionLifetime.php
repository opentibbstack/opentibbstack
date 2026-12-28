<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use OpenTibbStack\Core\Access\RouteDeclarations;
use OpenTibbStack\Core\Database\DriverDiagnosis;
use OpenTibbStack\Core\Models\Landlord\Identity;
use OpenTibbStack\Core\Tenancy\HandoffHosts;
use OpenTibbStack\Core\Tenancy\NeutralNotFound;
use OpenTibbStack\Core\Tenancy\TenantHost;
use Spatie\Multitenancy\Contracts\IsTenant;
use Symfony\Component\HttpFoundation\Response;

/**
 * The one place a session's life is decided (Phase 2 deliverable 13, decision
 * 0026 section 5, task T17). Registered under the alias `ots.session`.
 *
 * Four refusals, one answer. A signed-in session is ended, audited and answered
 * with {@see SessionEnded} when:
 *
 *  - it carries no stamp at all — every session signed in before this release,
 *    and every session whose stamps a client has removed;
 *  - the credential version it was opened against no longer matches the identity
 *    row — an operator's `ots:set-identity-password` or
 *    `ots:reset-identity-factors`, or the person's own sign-out on another host;
 *  - it has lived longer than the absolute limit, measured from the **central**
 *    sign-in and carried onto a practice host by the handoff token;
 *  - it has gone longer than the idle limit without a request that counted as
 *    activity.
 *
 * ## Where it sits, and why that is exact
 *
 * In the `web` group and pinned in the middleware priority list immediately after
 * `ShareErrorsFromSession` and immediately before `Access\CentralRoute`:
 *
 *  - **after `StartSession`**, because a gate that ran before the session exists
 *    would read nothing. This is why it is a group middleware and not a global
 *    one — `Tenancy\ResolveTenant` is global precisely so it runs *before* the
 *    session.
 *  - **before `CentralRoute`, `PracticeRoute` and `RequirePermission`**, because
 *    all three read the authenticated user and a dead session must not reach a
 *    check that would admit it.
 *  - **before `PreventRequestForgery`**, because a 419 reachable by a dead
 *    session on a practice host, where an unknown host answers a 404, is the
 *    oracle `Tenancy\NeutralNotFound` exists to prevent (task T9's rule, kept by
 *    tasks T10 and T17).
 *  - **in the priority list and not merely in the group**, because the list is
 *    what Laravel sorts a route's middleware by. `Identity\RequirePasskeys` is
 *    the house example of an alias deliberately left out of it, and what happens
 *    to one that is: the sorter leaves it after every prioritised entry.
 *
 * It is **not** an access declaration. `Access\RouteDeclarations` counts four
 * aliases and this is not one of them, so a route carrying it still declares
 * exactly one access rule.
 *
 * ## A dead session must not block a page a stranger may use
 *
 * The gate always ends and audits a dead session. What happens next depends on
 * what the matched route admits, read from the declaration rather than from a
 * list of paths:
 *
 *  - a route that admits somebody with no identity — `ots.public`,
 *    `ots.central:guest`, `ots.central:pending`, `ots.practice:guest` — **carries
 *    on as a stranger**. Without this, yesterday's stored practice session would
 *    interrupt `GET /practice/enter` and the handoff would fail every morning;
 *  - a route that needs one — the bare `ots.central`, the bare `ots.practice`,
 *    `ots.can` — is answered by {@see SessionEnded}.
 *
 * After an end, nothing later in the request may still see the user. The guard's
 * own `logout()` sets that, and this also replaces the request's user resolver,
 * so a `Logout` listener that threw cannot leave a resolved user behind for
 * `PracticeRoute` to admit. (`setUserResolver()` is a `Request` method and
 * reaches no guard; decision 0022 section 1's method scan matches `setUser(`,
 * which this is not.)
 *
 * ## The one exempt route
 *
 * `POST /sign-out` ({@see SIGN_OUT_ROUTE}). Somebody whose central session went
 * idle and who presses "Sign out" must still end their practice sessions, and the
 * gate would otherwise have thrown the session away before the controller could
 * raise the version. The exemption is by **route name**, which the server
 * decides, never by path matching on a request. CSRF still applies there, and
 * {@see SignInSession::signOutEverywhere()} raises the version only when the
 * asking session's stamp still matches the row.
 *
 * ## What it costs
 *
 * On any route that already reads the user — `ots.central`, `ots.practice`,
 * `ots.can` — nothing: `credential_version` is a column on the identity row the
 * guard has already loaded, so the comparison is free. On an `ots.public` route a
 * browser carrying a signed-in cookie now causes one primary-key read where it
 * caused none, which is the price of the gate answering on every route.
 *
 * ## A landlord that cannot be reached
 *
 * `$request->user()` resolves the account through the Eloquent user provider,
 * which is a query: an unreachable landlord throws a `QueryException` out of it
 * rather than answering null. That is answered with the existing 503 page and
 * **the session is not ended** — an outage is not a reason to sign people out,
 * and a session ended for a cause nobody can read is a session nobody can get
 * back. Nothing of the driver's message reaches the response.
 *
 * Internal (decision 0014 section 3). A route gets it from the group, not by
 * declaring it.
 */
final readonly class EnforceSessionLifetime
{
    /**
     * The alias the skeleton registers this middleware under.
     */
    public const string ALIAS = 'ots.session';

    /**
     * The one route this gate does not answer on: see the class docblock.
     */
    public const string SIGN_OUT_ROUTE = 'ots.sign-out';

    /**
     * @param  Closure(): (IsTenant)  $tenants  The configured tenant model, as a
     *                                          factory — the shape
     *                                          `Access\CentralRoute` and
     *                                          `Tenancy\RequireTenant` both take
     *                                          it in: the binding is spatie's,
     *                                          made from
     *                                          `multitenancy.tenant_model` while
     *                                          the application boots.
     * @param  Closure(): int  $now  The current Unix timestamp, injected so a
     *                               test can pin it without travelling.
     */
    public function __construct(
        private SessionLifetime $lifetime,
        private SessionDeadlines $deadlines,
        private SignInSession $signIn,
        private HandoffSession $handoff,
        private HandoffHosts $hosts,
        private SessionEnded $ended,
        private NeutralNotFound $notFound,
        private Closure $tenants,
        private Closure $now,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();

        if ($route instanceof Route && $route->getName() === self::SIGN_OUT_ROUTE) {
            return $next($request);
        }

        try {
            $user = $request->user();
        } catch (QueryException $exception) {
            // The identity row could not be read. Report the diagnosis and not
            // the exception: the message carries the database host, port and
            // name whatever the masking option says.
            report(DriverDiagnosis::of($exception));

            return $this->notFound->unavailable($request);
        }

        if ($user === null) {
            // Nobody is signed in: a stranger, or a session that has only ever
            // been pending. There is nothing to end, nothing to audit, and
            // nothing about the answer changes.
            return $next($request);
        }

        $cause = $this->causeFor($user);

        if ($cause === null) {
            $this->lifetime->touch();

            return $next($request);
        }

        // The central host to send a practice host's browser back to, read
        // **before** the session is ended: ending it invalidates the whole
        // store, which takes `ots.handoff_central` with it (decision 0024
        // section 11's reason for the order in `TenantHandoff::leave()`).
        $origin = $this->centralOrigin();

        $this->signIn->endSession($cause);

        // Belt and braces, and see the class docblock: `Auth::logout()` already
        // stops the guard resolving anybody, unless a listener threw on the way.
        $request->setUserResolver(static fn (): null => null);

        if ($route instanceof Route && RouteDeclarations::admitsWithoutIdentity($route)) {
            return $next($request);
        }

        return $this->ended->response($request, $origin);
    }

    /**
     * Why this session may not go on, or null when it may.
     *
     * The order is the order the causes are **reported** in, and it is deliberate.
     * A credential change is asked before either deadline because it is a fact
     * about the account rather than about this session: a session that is both
     * revoked and idle has to be recorded as revoked, or the one audit entry
     * proving that an operator's reset reached a signed-in session would read as
     * somebody wandering off for an hour. The absolute deadline is asked before
     * the idle one for the narrower version of the same reason: it is the cause
     * that cannot be argued with.
     */
    private function causeFor(Authenticatable $user): ?string
    {
        if (! $user instanceof Identity) {
            // A user provider this gate was not built for. It denies rather than
            // guessing what the value means — the narrowing `RequirePermission`
            // and `PracticeRoute` already apply — and `config/auth.php` pins the
            // model, so this is unreachable in OTS.
            return SignInSession::CAUSE_UNSTAMPED;
        }

        $startedAt = $this->lifetime->startedAt();
        $seenAt = $this->lifetime->seenAt();
        $version = $this->lifetime->version();

        if ($startedAt === null || $seenAt === null || $version === null) {
            return SignInSession::CAUSE_UNSTAMPED;
        }

        if ($version !== CredentialVersion::onRow($user)) {
            return SignInSession::CAUSE_CREDENTIAL_VERSION;
        }

        $now = ($this->now)();

        if ($now - $startedAt >= $this->deadlines->absoluteSeconds()) {
            return SignInSession::CAUSE_ABSOLUTE;
        }

        if ($now - $seenAt >= $this->deadlines->idleSeconds()) {
            return SignInSession::CAUSE_IDLE;
        }

        return null;
    }

    /**
     * The central origin to send this browser to, or null on a central host.
     *
     * Built from the host OTS resolved through its own configured list
     * ({@see HandoffHosts::resolveCentralHost()}), which falls back to the
     * canonical central host, and never from a value that arrived on the request
     * (AGENTS.md rule 17).
     */
    private function centralOrigin(): ?string
    {
        $model = ($this->tenants)();

        if (! $model::checkCurrent()) {
            return null;
        }

        return TenantHost::originForHost(
            $this->hosts->resolveCentralHost($this->handoff->centralHost()),
        );
    }
}
