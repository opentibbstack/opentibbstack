<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Closure;
use Illuminate\Http\Request;
use OpenTibbStack\Core\Tenancy\NeutralNotFound;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves a passkey route only where passkeys are switched on (Phase 2
 * deliverable 5, decision 0021 section 3, task T13). Registered under the alias
 * `ots.passkeys`.
 *
 * ## It is not an access declaration, and that is the point
 *
 * The four passkey routes declare `ots.central:pending` and carry this alias
 * **as well**. `RouteDeclarations` counts only the three access aliases, so the
 * route still declares exactly one rule and the pinned route table still reads
 * `ots.central:pending` — which is what keeps the table stable whether passkeys
 * are on or off. The routes are registered either way; what changes is what they
 * answer.
 *
 * Registering them conditionally was the alternative and was rejected: a route
 * table that differs per environment is a route table the check command cannot
 * pin, and "the route does not exist here" and "the route refuses here" would be
 * two different answers to a stranger.
 *
 * ## The neutral page, and why it comes from core
 *
 * A disabled installation answers byte for byte as an unknown path does. Not
 * `abort(404)`, which renders Laravel's own page and would be distinguishable;
 * not a sentence, which would say that this platform has a passkey feature it has
 * turned off.
 *
 * This lives in core rather than in the controller because the `App` layer may
 * not name `NeutralNotFound` (decision 0014 section 4), and a published exception
 * mapped to the page in `bootstrap/app.php` would put the feature's name into the
 * published surface for no gain.
 *
 * ## It never runs ahead of the host rule
 *
 * `ots.central:pending` is in the framework's middleware priority list through
 * `bootstrap/app.php`; this alias is not, so Laravel's `SortedMiddleware` leaves
 * it after the prioritised entries. A practice host therefore still gets the
 * neutral not-found page from `CentralRoute`, before this middleware is reached,
 * and a stranger cannot tell a practice subdomain from an installation with
 * passkeys off — both answer the same bytes. `MiddlewareOrderTest` pins the
 * order, and `PasskeyRouteAccessTest` pins that the bytes match.
 *
 * Internal (decision 0014 section 3). A route declares it by its alias.
 */
final class RequirePasskeys
{
    /**
     * The alias the skeleton registers this middleware under.
     */
    public const string ALIAS = 'ots.passkeys';

    /**
     * @param  Closure(): bool  $enabled  Whether `ots.passkeys` is on, as a
     *                                    factory so configuration is read per
     *                                    request. The value has already been
     *                                    refused at boot if it is not a boolean
     *                                    ({@see PasskeyScope}).
     */
    public function __construct(
        private readonly NeutralNotFound $notFound,
        private readonly Closure $enabled,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! ($this->enabled)()) {
            return $this->notFound->response($request);
        }

        return $next($request);
    }
}
