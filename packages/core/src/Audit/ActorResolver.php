<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Audit;

use Closure;

/**
 * Works out who an audit entry is about, on the server (task T-A2).
 *
 * Phase 1 has two answers, because it has no accounts:
 *
 *  - a console process is a human at a terminal, labelled with the
 *    operating-system account it really runs as (`OsUser`);
 *  - anything else is the application acting on its own.
 *
 * Phase 2 adds the third: an authenticated OTS account, whose id goes in
 * `actor_id` and whose label is stored encrypted like the other two
 * (`Actor::user()`, decision 0016). That change belongs here, in one place, so
 * that every audited write path gains it at once.
 *
 * The actor is never taken from a caller or from input (AGENTS.md rule 17). A
 * request that could name its own actor could name somebody else's.
 *
 * Whether the process is a console one arrives as a closure rather than as the
 * application, so this class can be unit-tested without booting one.
 */
final readonly class ActorResolver
{
    /**
     * @param  Closure(): bool  $runningInConsole
     */
    public function __construct(
        private OsUser $osUser,
        private Closure $runningInConsole,
    ) {}

    public function resolve(): Actor
    {
        if (($this->runningInConsole)()) {
            return Actor::cli($this->osUser->label());
        }

        return Actor::system();
    }
}
