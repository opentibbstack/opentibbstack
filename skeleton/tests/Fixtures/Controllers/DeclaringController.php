<?php

declare(strict_types=1);

namespace Tests\Fixtures\Controllers;

use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use OpenTibbStack\Core\Access\PublicRoute;

/**
 * A controller that carries its own declaration (Phase 2 deliverable 10,
 * task T7).
 *
 * MASTERPLAN's carried note says Phase 2 "enforces deny-by-default for routes
 * **and controllers**", and this fixture is what makes that one mechanism rather
 * than two: the declaration is on the controller, not on the route, and
 * `Route::gatherMiddleware()` merges the two lists, so the listener reads it
 * without knowing which of them it came from.
 *
 * It declares `ots.public` rather than a permission because this fixture exists
 * to prove where a declaration may live, not what a permission does — that is
 * `PermissionGateTest`, which needs a tenant and a signed-in identity.
 */
final class DeclaringController implements HasMiddleware
{
    /**
     * @return list<Middleware|string>
     */
    public static function middleware(): array
    {
        return [PublicRoute::ALIAS];
    }

    public function show(): string
    {
        return 'declared';
    }
}
