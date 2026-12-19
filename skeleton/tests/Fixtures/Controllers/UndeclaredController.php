<?php

declare(strict_types=1);

namespace Tests\Fixtures\Controllers;

/**
 * A controller that declares nothing (Phase 2 deliverable 10, task T7).
 *
 * The other half of {@see DeclaringController}: a controller action reached by a
 * route that declares nothing either is refused, so moving a handler out of a
 * closure and into a controller is not a way around the rule.
 *
 * It must stay undeclared. If a later task gives it a declaration, the test that
 * uses it proves nothing, and the thing it was proving — that a controller
 * action is not exempt — goes unproved.
 */
final class UndeclaredController
{
    public function show(): string
    {
        return 'handler';
    }
}
