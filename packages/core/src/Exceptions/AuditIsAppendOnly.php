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
 * Thrown when code tries to change or remove an audit entry (AGENTS.md rule 20,
 * task T-A2).
 *
 * The audit log is append-only. There are three walls in front of that rule and
 * this exception is the first two:
 *
 *  1. the model, `OpenTibbStack\Core\Models\Landlord\AuditEntry`, which refuses
 *     every Eloquent route to an update or a delete and throws this;
 *  2. `StatementPolicy`, which refuses the SQL itself and throws
 *     `StatementRefused` — that is the wall a query builder or a hand-written
 *     statement meets, because it never goes near the model;
 *  3. a MySQL user with no `UPDATE` or `DELETE` grant on the audit tables,
 *     which decision 0007 requires and Phase 3 configures.
 *
 * Two exceptions rather than one on purpose. This one means "a developer wrote
 * `$entry->delete()`", which is a mistake in application code and reads as one.
 * `StatementRefused` means "a statement that would have changed a protected
 * table reached the connection", which is the one worth alerting on.
 *
 * The message carries the entry's id and the method that was called. It carries
 * no column value: the reason, the context, the actor label and the IP address
 * of an audit entry are encrypted precisely so that they stay out of logs and
 * error reports (AGENTS.md rule 11).
 *
 * This is published surface: application code may catch it (decision 0014
 * section 2).
 */
final class AuditIsAppendOnly extends RuntimeException
{
    /**
     * @param  string  $method  The method that was called, as a developer
     *                          wrote it, so the message points at the line
     *                          to delete.
     * @param  int|string|null  $id  The entry's key, or null for one that has
     *                               not been saved.
     */
    private function __construct(
        public readonly string $method,
        public readonly int|string|null $id,
        string $reason,
    ) {
        parent::__construct(sprintf(
            'Refusing [%s] on audit entry [%s]: %s The audit log is append-only (AGENTS.md rule 20).',
            $method,
            $id ?? 'unsaved',
            $reason,
        ));
    }

    /**
     * An attempt to change a row that is already there.
     */
    public static function cannotUpdate(string $method, int|string|null $id): self
    {
        return new self($method, $id, 'an entry that has been written is never changed.');
    }

    /**
     * An attempt to remove a row.
     */
    public static function cannotDelete(string $method, int|string|null $id): self
    {
        return new self($method, $id, 'an entry that has been written is never removed.');
    }
}
