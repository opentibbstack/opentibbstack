<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use RuntimeException;
use Throwable;

/**
 * Seeding a tenant's defaults stopped, and no row from the run survives
 * (MASTERPLAN Phase 2 deliverable 15, task T5).
 *
 * ## No role name, in the message or in the chain
 *
 * A role is named by `id` and a count. `roles.name` is plain and a custom name
 * is free text a practice typed, so it may hold a person's name and never
 * reaches a message, a log line, an audit entry or a context bag (Max, task T4;
 * `AGENTS.md` rule 11).
 *
 * The previous exception is never the `QueryException` either. MySQL builds its
 * error 1062 message out of the value that collided, which on `roles.name` is
 * exactly the role name this class must not carry, and T12b's binding masking
 * does not touch the driver's own reason. So {@see SeedTenantDefaults} replaces
 * it with `OpenTibbStack\Core\Database\DriverDiagnosis`, which carries a
 * SQLSTATE and a driver error number and nothing else, and which builds a fresh
 * exception so the original cannot be reached back through `getPrevious()`.
 * This is the catch the roles migration says the first writer owes.
 *
 * ## Internal, and deliberately not in `Core\Exceptions`
 *
 * Thrown by {@see SeedTenantDefaults} and caught by {@see CreateTenant}, both
 * `CoreInternal` (decision 0014 sections 2 and 3). An application cannot reach
 * the writer, so there is no caller outside core with anything to catch, and
 * publishing it would freeze a Phase 2 shape as versioned surface while
 * deliverable 8's copy-from-base is still to be built. The shape
 * `OpenTibbStack\Core\Identity\MembershipRefused` uses, for the reasons it
 * gives.
 */
final class TenantSeedingRefused extends RuntimeException
{
    private function __construct(
        string $message,
        public readonly SeedingRefusal $refusal,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }

    /**
     * A role already holds one of the built-in names without being built in.
     *
     * The row is named by `id`, and how many such rows there were, because the
     * names themselves are the one thing this class may not print — and an
     * operator reading it has `built_in` and the id, which is enough to find the
     * row.
     *
     * @param  list<int>  $roleIds
     */
    public static function builtInNameTaken(array $roleIds): self
    {
        return new self(
            sprintf(
                'Seeding stopped: %d role row(s) already carry a built-in role name with built_in = 0, as id(s) '
                .'[%s]. A built-in name belongs to a role tenant seeding wrote, so nothing was granted onto them '
                .'and nothing was inserted. The names are not reported: a role name never leaves its row '
                .'(task T4). An operator decides what those rows are.',
                count($roleIds),
                implode(', ', $roleIds),
            ),
            SeedingRefusal::BuiltInNameTaken,
        );
    }

    /**
     * A row in `roles` did not arrive in the shape the schema produces.
     *
     * The id, the name and the flag are read as `int`, `string` and
     * `int|bool`; anything else means the table is not the table this code was
     * written against. Reading such a row as "no such role" would grant onto a
     * row nobody has looked at, so it fails closed instead. The row is not
     * described, because describing it would mean printing it.
     */
    public static function roleRowUnreadable(): self
    {
        return new self(
            'Seeding stopped: a row in the roles table did not arrive in the shape the schema produces, so nothing '
            .'was inserted and nothing was granted. The row is not reported: a role name never leaves its row '
            .'(task T4).',
            SeedingRefusal::WriteFailed,
        );
    }

    /**
     * A role that was just inserted could not be read back by name.
     *
     * Unreachable: the insert either wrote the row or the unique key refused it,
     * and a refusal arrives as a `QueryException`. It is here because the
     * alternative to failing closed is writing a grant row with no role behind
     * it, and no role name may be printed to say which one went missing.
     */
    public static function roleMissingAfterInsert(): self
    {
        return new self(
            'Seeding stopped: a built-in role was inserted and could not be read back, so no permission was '
            .'granted and nothing from this run survives. Which role is not reported: a role name never leaves '
            .'its row (task T4).',
            SeedingRefusal::WriteFailed,
        );
    }

    /**
     * The transaction failed for some other reason, so nothing was written.
     *
     * `$diagnosis` is `DriverDiagnosis::of()`'s carrier. Its sentence is
     * appended so that an operator diagnosing an outage has the pair in front of
     * them without reading a stack trace — the shape `MembershipRefused` uses.
     *
     * The commonest cause is a unique key: `roles.name` or
     * `(role_id, permission)` refusing a row that appeared between this run's
     * read and its insert. The keys are the guard, and this is what the guard
     * firing looks like.
     */
    public static function writeFailed(RuntimeException $diagnosis): self
    {
        return new self(
            'A tenant\'s default roles could not be written, so none of them were. '.$diagnosis->getMessage(),
            SeedingRefusal::WriteFailed,
            $diagnosis,
        );
    }
}
