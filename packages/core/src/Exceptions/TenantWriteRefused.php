<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Exceptions;

use OpenTibbStack\Core\Enums\StatementVerb;
use OpenTibbStack\Core\Enums\TenantState;
use RuntimeException;

/**
 * Thrown when a write is refused because the tenant's state does not permit one
 * (decision 0008, Phase 1 deliverable 7, task T10).
 *
 * Decision 0008: "`read-only` is enforced on the server for every write path,
 * not only in the UI." This is what that enforcement throws. It comes from the
 * write gate in front of every statement on the tenant connection, so it reaches
 * a caller from any write path at all — a request, a Livewire action, a
 * procedural page, a queued job, a console command, a raw statement — without
 * that path having asked for the check.
 *
 * ## What it carries, and what it must never carry
 *
 * The connection name, the statement's verb, the tenant id and the state that
 * refused the write. Deliberately nothing else:
 *
 *  - **no practice name.** Decision 0015 classifies `tenants.name` as encrypted
 *    data, so a tenant is identified by `id` in anything a log file holds.
 *  - **no statement in the message.** A refused write can hold personal or
 *    clinical data in its literals (`AGENTS.md` rule 11), and an exception
 *    message reaches logs, error pages and bug reports. The literal-free rewrite
 *    is available through {@see sanitizedStatement()} for a developer with a
 *    debugger in hand, exactly as {@see StatementRefused} does it, and is never
 *    interpolated into the message.
 *  - **no bindings and no driver message** (`AGENTS.md` rules 11 and 12).
 *
 * Published surface: application code and module code catch it, and the skeleton
 * renders it (decision 0014 section 2). The four properties are therefore
 * versioned — changing them needs a proposal (`AGENTS.md` section 10).
 */
final class TenantWriteRefused extends RuntimeException
{
    /**
     * @param  int|null  $tenantId  Null only for the fail-closed branch, where a
     *                              statement reached the tenant connection with
     *                              no tenant current and there is no id to name.
     * @param  TenantState|null  $state  Null for the same branch, for the same
     *                                   reason.
     */
    private function __construct(
        public readonly string $connection,
        public readonly StatementVerb $verb,
        public readonly ?int $tenantId,
        public readonly ?TenantState $state,
        string $message,
        private readonly string $sanitizedStatement,
    ) {
        parent::__construct($message);
    }

    /**
     * The tenant's state refuses every write, and this statement is one.
     */
    public static function stateRefusesWrites(
        string $connection,
        StatementVerb $verb,
        int $tenantId,
        TenantState $state,
        string $sanitizedStatement,
    ): self {
        return new self(
            $connection,
            $verb,
            $tenantId,
            $state,
            sprintf(
                'Refusing a [%s] on connection [%s]: tenant [%d] is [%s], and that state is read-only on the '
                .'server for every write path (decision 0008). The data is still readable.',
                $verb->value,
                $connection,
                $tenantId,
                $state->value,
            ),
            $sanitizedStatement,
        );
    }

    /**
     * More than one statement in one string, aimed at a tenant whose state
     * refuses writes.
     *
     * Refused whatever the verbs are, and refused inside the maintenance window
     * as well. The gate reads the verb of the first statement, so a second one
     * would travel unread — and `unprepared()` reaches `PDO::exec()`, which runs
     * every statement in the string.
     */
    public static function multipleStatements(
        string $connection,
        StatementVerb $verb,
        int $tenantId,
        TenantState $state,
        string $sanitizedStatement,
    ): self {
        return new self(
            $connection,
            $verb,
            $tenantId,
            $state,
            sprintf(
                'Refusing a multi-statement string on connection [%s] while tenant [%d] is [%s]. Only the first '
                .'statement can be read, so the rest are refused with it (decision 0008).',
                $connection,
                $tenantId,
                $state->value,
            ),
            $sanitizedStatement,
        );
    }

    /**
     * The statement is inside the schema maintenance window, and the window does
     * not permit it.
     *
     * The window exists for one job — running a reviewed tenant migration inside
     * a tenant whose state refuses every other write — so it permits that job's
     * statements and no others. A write to a table other than the migrator's own
     * is not that job.
     */
    public static function windowDoesNotPermit(
        string $connection,
        StatementVerb $verb,
        int $tenantId,
        TenantState $state,
        string $reason,
        string $sanitizedStatement,
    ): self {
        return new self(
            $connection,
            $verb,
            $tenantId,
            $state,
            sprintf(
                'Refusing a [%s] on connection [%s] inside the tenant schema maintenance window: tenant [%d] is '
                .'[%s] and %s The window permits a reviewed migration\'s own statements and nothing else '
                .'(decision 0008).',
                $verb->value,
                $connection,
                $tenantId,
                $state->value,
                $reason,
            ),
            $sanitizedStatement,
        );
    }

    /**
     * A statement reached the tenant connection with no tenant current.
     *
     * Unreachable in practice: `OpenTibbStack\Core\Tenancy\TenantConnection`
     * refuses to resolve the connection while it holds no tenant, so there is no
     * connection to run a statement on. The branch exists so that a future
     * change which made it reachable would fail in the safe direction instead of
     * writing to whatever the connection last pointed at.
     */
    public static function noCurrentTenant(
        string $connection,
        StatementVerb $verb,
        string $sanitizedStatement,
    ): self {
        return new self(
            $connection,
            $verb,
            null,
            null,
            sprintf(
                'Refusing a [%s] on connection [%s]: no tenant is current, so no state could permit it '
                .'(decision 0008).',
                $verb->value,
                $connection,
            ),
            $sanitizedStatement,
        );
    }

    /**
     * The refused statement with every string and numeric literal replaced by a
     * question mark, for a developer tracking down where it came from.
     *
     * Never log this. It is literal-free by construction, but it still shows
     * which columns were touched.
     */
    public function sanitizedStatement(): string
    {
        return $this->sanitizedStatement;
    }
}
