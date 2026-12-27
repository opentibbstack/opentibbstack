<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Access;

use Illuminate\Routing\Events\RouteMatched;

/**
 * Deny by default, for every matched route (Phase 2 deliverable 10,
 * acceptance check "a route with no declared permission is refused", task T7).
 *
 * A route is reachable because it declares one of four things (three until task
 * T10 added `ots.practice`). This listener is
 * what makes the sentence true for routes nobody remembered to declare: it runs
 * on every match, reads the declaration through {@see RouteDeclarations}, and
 * throws {@see RouteDeclarationInvalid} when there is not exactly one valid one.
 *
 * ## Why an event listener and not middleware
 *
 * Middleware cannot ask this question.
 *
 *  - **Global middleware runs before the router dispatches**, so there is no
 *    matched route to read a declaration from: `$request->route()` is null at
 *    that point in the pipeline.
 *  - **Group middleware is a check the next route can be registered outside
 *    of.** `ResolveTenant` names the same failure for the host rule: putting a
 *    rule on a route group leaves "a check a later route can be added outside
 *    of". A module's service provider registering its own routes with its own
 *    group would simply never meet it.
 *
 * `RouteMatched` fires for every route the router matches, whatever its group,
 * prefix, priority or package, before the middleware pipeline is built, and a
 * route cannot opt out of it. That is the property deny-by-default needs: the
 * check is not something a route carries, it is something that happens to every
 * route.
 *
 * ## Why throwing is right here, where `RequireTenant` refuses by returning
 *
 * `RequireTenant` deliberately does not throw: a tenant path requested on the
 * central host "is an ordinary event on a public platform, and it must not cost
 * an exception, a stack trace and a log line every time a crawler finds one".
 * An undeclared route is the opposite — it is a defect in the application's own
 * code, it is the same defect on every request, and an operator needs the log
 * line. A listener also cannot return a response, which is a fit rather than a
 * constraint: the one thing to do here is to stop the request.
 *
 * The skeleton renders it as the neutral not-found page, so the requester learns
 * nothing.
 *
 * ## It reads the permission registry, and therefore seals it
 *
 * An `ots.can` naming a permission the installed code does not offer is refused
 * (see {@see DeclarationRefusal::UnregisteredPermission}), which means the first
 * matched request reads the registry and seals it. That is after every service
 * provider has booted, which is the point at which task T3 wants it sealed: "a
 * registry that can grow after a gate has already answered gives two answers in
 * one request".
 *
 * Internal (decision 0014 section 3).
 */
final class RefuseUndeclaredRoutes
{
    public function __construct(private readonly RouteDeclarations $declarations) {}

    /**
     * @throws RouteDeclarationInvalid when the matched route may not be served.
     */
    public function handle(RouteMatched $event): void
    {
        $route = $event->route;

        $refusal = $this->declarations->refusalFor($route);

        if ($refusal === null) {
            return;
        }

        throw RouteDeclarationInvalid::route(
            $refusal,
            implode('|', $route->methods()),
            $route->uri(),
        );
    }
}
