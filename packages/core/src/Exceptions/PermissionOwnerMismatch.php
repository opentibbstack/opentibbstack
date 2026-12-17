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
 * A provider declared a permission it does not own (Phase 2 deliverable 9,
 * task T3).
 *
 * The owner segment of a permission name is enforced, not conventional. A
 * provider offers names under its own owner() and nothing else, so the first
 * segment of a name can be read as a statement of who owns it — which is what
 * Phase 6's per-tenant enable and disable relies on when it filters a disabled
 * module's permissions out, and what keeps one module from claiming a prefix
 * another module will want.
 *
 * `core` is reserved. The catalogue builds core's own provider itself, so the
 * privileged provider is identified by which object the catalogue constructed
 * and never by a string: a module returning `core` from owner() is refused even
 * though the string is the same one core's own provider returns.
 *
 * ## What it carries, and why that is safe
 *
 * The permission name and the owner, and nothing else. Both are code constants
 * rather than input — no personal or clinical data is reachable from here
 * (`AGENTS.md` rule 11) — and both are pattern-validated before they can get
 * this far: the owner by `Permission::assertOwner()` and the name by
 * `Permission::named()`, so the values interpolated below hold only a to z, 0 to
 * 9, the hyphen and, in a name, two dots.
 *
 * Published surface: a module author catches this (decision 0014 section 2).
 */
final class PermissionOwnerMismatch extends RuntimeException
{
    private function __construct(
        string $message,
        public readonly ?string $permission,
        public readonly string $owner,
    ) {
        parent::__construct($message);
    }

    /**
     * The provider offered a name under someone else's owner.
     *
     * @param  string  $permission  A name that has already passed
     *                              `Permission::named()`.
     * @param  string  $owner  The provider's own owner, already validated.
     */
    public static function outsideOwner(string $permission, string $owner): self
    {
        return new self(
            sprintf(
                'Permission [%s] is not owned by [%s], so nothing was registered. A provider declares only names '
                .'whose first segment is its own owner.',
                $permission,
                $owner,
            ),
            $permission,
            $owner,
        );
    }

    /**
     * The provider claimed the reserved owner `core`.
     *
     * No permission name is named, because the claim is refused at the owner
     * before any name is looked at.
     *
     * @param  string  $owner  The reserved owner, as the provider returned it.
     */
    public static function reservedOwner(string $owner): self
    {
        return new self(
            sprintf(
                'Owner [%s] is reserved for the framework, so nothing was registered. Core registers its own '
                .'permissions through a provider the registry builds itself, and no other provider may claim that '
                .'owner. Choose the module\'s own slug.',
                $owner,
            ),
            null,
            $owner,
        );
    }
}
