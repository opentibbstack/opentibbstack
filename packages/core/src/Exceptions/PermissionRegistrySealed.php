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
 * Something tried to register a permission after the set had been read (Phase 2
 * deliverable 9, task T3).
 *
 * The first read of the registry seals it. A registration after that is refused,
 * because a set that grows while the application is answering gives two answers
 * in one request: a gate that denied a permission early and allows it later is
 * exactly the shape a late registration would use to widen access.
 *
 * Registration therefore belongs in the registering package's service provider,
 * which runs before anything asks the registry a question. Phase 6's module
 * discovery registers in the same window.
 *
 * Unlike a refused registration, this leaves the registry **usable**: the set is
 * the one that was already read and reviewed, and a working application does not
 * go down because something tried to add to it too late. What is refused is the
 * addition, not the registry.
 *
 * The message names no permission: nothing was accepted, so there is nothing to
 * identify, and the provider's own stack frame is what says who called.
 *
 * Published surface: a module author catches this (decision 0014 section 2).
 */
final class PermissionRegistrySealed extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(
            'The permission registry has already been read, so nothing was registered. Permissions are registered '
            .'from a service provider, before anything asks the registry a question: a set that grew while the '
            .'application was answering would give two answers in one request.',
        );
    }
}
