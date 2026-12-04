<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Database;

use OpenTibbStack\Core\Enums\StatementVerb;

/**
 * One protected table and the verbs it accepts.
 *
 * There is a single named constructor, appendOnly(), and no general one. The
 * only protection the framework needs is the one AGENTS.md rule 20 describes:
 * rows go in and nothing ever changes or removes them. A constructor taking an
 * arbitrary verb list would let a caller register a table as protected while
 * quietly permitting UPDATE, which reads as protection in a code review and is
 * not.
 */
final readonly class StatementRule
{
    /**
     * @param  list<StatementVerb>  $allowedVerbs
     */
    private function __construct(
        public string $table,
        public array $allowedVerbs,
    ) {}

    /**
     * An append-only table: a plain SELECT to read it, a plain INSERT to add to
     * it, nothing else.
     *
     * "Plain" is enforced by StatementPolicy rather than expressed here, because
     * it is about the shape of the statement and not about its verb: an
     * `INSERT ... ON DUPLICATE KEY UPDATE` leads with INSERT and still changes
     * rows that are already there.
     */
    public static function appendOnly(string $table): self
    {
        return new self($table, [StatementVerb::Select, StatementVerb::Insert]);
    }

    public function allows(StatementVerb $verb): bool
    {
        return in_array($verb, $this->allowedVerbs, true);
    }
}
