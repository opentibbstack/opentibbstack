<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Access;

use RuntimeException;

/**
 * A route was matched that may not be served (Phase 2 deliverable 10, task T7).
 *
 * Thrown by {@see RefuseUndeclaredRoutes} when a route declares nothing, more
 * than one thing, or an `ots.can` the check command would refuse. The skeleton
 * renders it as the neutral not-found page: a misconfigured route tells a
 * stranger nothing about itself, not even that it is misconfigured.
 *
 * ## Internal on purpose, where `AccessDenied` is published
 *
 * An application catches `AccessDenied` because "this person lacks this
 * permission" is a condition an application answers in its own words. Nothing
 * catches this one: a route with no declaration is a defect in the code that
 * registered the route, and the only correct handling is to fix the route. It is
 * therefore internal (decision 0014 section 3), and the skeleton names it in
 * `bootstrap/app.php` for its render rule — the one reference the routes and
 * config scanner allows.
 *
 * ## It is reported, and the message is for an operator
 *
 * This is the one refusal in OTS that an operator must see in the log: a defect
 * that is in production is in every deployment of that release. The message
 * names the method, the URI and the refusal, which are the three things needed
 * to find the route, and nothing else — no identity, no tenant, no role, and
 * nothing from the request but the address the requester sent itself.
 */
final class RouteDeclarationInvalid extends RuntimeException
{
    private function __construct(
        public readonly DeclarationRefusal $refusal,
        public readonly string $method,
        public readonly string $uri,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function route(DeclarationRefusal $refusal, string $method, string $uri): self
    {
        return new self(
            $refusal,
            $method,
            $uri,
            sprintf('The route %s /%s %s', $method, ltrim($uri, '/'), $refusal->reason()),
        );
    }
}
