<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Enums\TenantStateChangeRefusal;

/**
 * What {@see ChangeTenantState} did to one tenant (Phase 1 deliverables 7 and 8,
 * task T11).
 *
 * Returned for the two outcomes that are not failures: the state was changed, or
 * the tenant was already in the state asked for. Every other outcome is a
 * `TenantStateChangeRefused`, thrown, because a caller that ignored a return
 * value would carry on as though a practice had been suspended when it had not.
 *
 * ## What it carries, and what it must never carry
 *
 * The tenant's id and its subdomain, the two states, how many migrations ran,
 * and nothing else that identifies the practice. Never the name (decision
 * 0015), never the database name or the MySQL account, never the reason the
 * operator gave — that is stored encrypted in the audit entry and is not handed
 * back to be printed (`AGENTS.md` rule 11).
 *
 * Internal (decision 0014 section 3).
 */
final readonly class TenantStateChange
{
    /**
     * @param  int  $migrations  How many tenant migrations ran on the way in.
     *                           Zero for a move that needs no schema check and
     *                           for a tenant that had nothing pending.
     * @param  TenantStateChangeRefusal|null  $refusal  Null when the state was
     *                                                  changed. `SameState`
     *                                                  when there was nothing
     *                                                  to change.
     */
    public function __construct(
        public int $id,
        public string $subdomain,
        public TenantState $from,
        public TenantState $to,
        public int $migrations = 0,
        public ?TenantStateChangeRefusal $refusal = null,
    ) {}

    /**
     * Whether the tenant's state was actually written.
     */
    public function changed(): bool
    {
        return $this->refusal === null;
    }
}
