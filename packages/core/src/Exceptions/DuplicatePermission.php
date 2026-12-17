<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Exceptions;

use RuntimeException;

/**
 * Two permissions claim one name (Phase 2 deliverable 9, task T3).
 *
 * One name, one permission. A second declaration is refused rather than
 * overwriting or being ignored, because either of those leaves the registry
 * describing something other than what a reviewer read in the source: a role
 * screen would offer one description while the gate answered for the other.
 *
 * Both collisions are this exception. A provider that declares the same name
 * twice is the same mistake as two providers that collide, and the registration
 * is refused either way.
 *
 * ## The name is in the message, and that is safe
 *
 * A permission name is a constant in code, not input and not personal or
 * clinical data, so `AGENTS.md` rule 11 does not reach it — and the name is the
 * whole diagnostic value here. It is also pattern-validated before it can get
 * this far: `Permission::named()` refuses anything outside the grammar, so the
 * value interpolated below holds only a to z, 0 to 9, the hyphen and two dots.
 *
 * Published surface: a module author catches this (decision 0014 section 2).
 */
final class DuplicatePermission extends RuntimeException
{
    private function __construct(
        string $message,
        public readonly string $permission,
    ) {
        parent::__construct($message);
    }

    /**
     * @param  string  $permission  A name that has already passed
     *                              `Permission::named()`, so it matches the
     *                              grammar.
     */
    public static function named(string $permission): self
    {
        return new self(
            sprintf(
                'Permission [%s] is already registered, so nothing was registered. One name is one permission: '
                .'a second declaration would leave the registry describing something other than the source.',
                $permission,
            ),
            $permission,
        );
    }
}
