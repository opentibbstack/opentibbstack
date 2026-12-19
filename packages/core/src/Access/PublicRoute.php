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
use Symfony\Component\HttpFoundation\Response;

/**
 * Declares that a route is reachable with no identity (Phase 2 deliverable 10,
 * task T7). Registered under the alias `ots.public`.
 *
 * It enforces nothing, and that is its whole job. Deny-by-default in OTS is not
 * "a route is closed unless a permission is declared"; it is **a route is closed
 * unless it declares something**, and "this page is open to anyone" is one of
 * the three things a route may declare. A route with no declaration is refused
 * by {@see RefuseUndeclaredRoutes} before any middleware runs.
 *
 * Without this alias the only way to publish an open page would be to leave the
 * declaration off, which is exactly the state the check exists to refuse, and
 * the checker could then never tell an open page from a forgotten one. With it,
 * every open page is a line somebody wrote and a reviewer can see in a diff.
 *
 * It is a pass-through rather than a route attribute or a `defaults()` entry so
 * that all three declarations are read the same way, from the same list, by the
 * same parser — and so that a declaration cannot be added in a second shape the
 * checker does not know about.
 *
 * Internal (decision 0014 section 3). A route declares it by its alias.
 */
final class PublicRoute
{
    /**
     * The alias the skeleton registers this middleware under.
     */
    public const string ALIAS = 'ots.public';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }
}
