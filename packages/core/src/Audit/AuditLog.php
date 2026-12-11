<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Audit;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;

/**
 * Writes entries to the central audit log (AGENTS.md rules 18 to 20, decision
 * 0007, task T-A2).
 *
 * The implementation behind `OpenTibbStack\Core\Contracts\WritesAudit`, bound
 * as a singleton by `CoreServiceProvider`. Callers pass scalars; this class
 * resolves everything a caller must not choose: who the actor is, what time it
 * is, which key the row is written under.
 *
 * ## Failing the action is the point
 *
 * `write()` throws. An audited change that commits while its audit entry does
 * not is exactly what rule 18 forbids, so the caller must let the failure
 * through rather than catching it.
 *
 * On the landlord side the change and its entry belong in **one transaction**,
 * with this call inside it: both land or neither does. A rolled-back `INSERT`
 * is not an `UPDATE` or a `DELETE`, so nothing about the append-only rule is
 * bent by that (it costs an auto-increment value, which no one counts).
 *
 * A change in a *tenant* database cannot share a transaction with an entry in
 * the landlord database — two connections, two transactions. The pattern there,
 * which task T6 is the first to need, is: write and commit the entry that says
 * the work was started, do the work, then write the entry that says how it
 * ended. Two entries, never one that lies about an outcome it could not see.
 *
 * ## The one tolerated failure
 *
 * `writeTolerantly()` swallows exactly one database error: the audit table does
 * not exist (`MissingTable`). It is for `ots:migrate-landlord`, which may be
 * the very run that creates the table, and for nothing else —
 * `skeleton/tests/Architecture/TolerantAuditWriteAllowlistTest.php` fails if a
 * second caller appears. Every other failure propagates from it unchanged.
 *
 * ## Why the entry arrives through a factory
 *
 * `$newEntry` looks like indirection for its own sake and is not: it is how the
 * two branches of `writeTolerantly()` are tested against a real database, by
 * pointing one write at a table that is not there and another at a table with
 * different columns. It cannot be used to weaken anything, because the only
 * thing a factory can change is which `AuditEntry` instance is filled — the
 * append-only refusals are on the model and the statement policy, not here.
 */
final readonly class AuditLog implements WritesAudit
{
    /**
     * The key reference written on new rows.
     *
     * Null means the application encrypter's key, which until Phase 3 is
     * `APP_KEY`. Phase 3 changes this one constant to the platform key's
     * reference and keeps `APP_KEY` as a read key; rows already written keep
     * the reference they were written with, because an audit row is never
     * rewritten (decision 0016).
     */
    private const ?string KEY_REFERENCE = null;

    /**
     * The shape of a subject type: a short, stable slug, not a class name.
     *
     * A class name in this column would make renaming a class a data migration
     * and would leak the internal layout of a module into central data.
     *
     * Anchored with `\A`, `\z` and the `D` modifier, as every validating pattern
     * in OTS is: `$` on its own also matches immediately before a trailing
     * newline, so `/^…$/` accepts `"tenant\n"` (task T12b).
     */
    private const string SUBJECT_TYPE_PATTERN = '/\A[a-z][a-z0-9_-]*\z/D';

    /**
     * Matches the `subject_type` column in the `landlord_audit` migration.
     */
    private const int SUBJECT_TYPE_MAX_LENGTH = 64;

    /**
     * @param  Closure(): ?string  $ip  The IP address of the request this is
     *                                  happening in, or null in the console.
     * @param  Closure(): AuditEntry  $newEntry  A fresh, unsaved entry.
     */
    public function __construct(
        private ActorResolver $actors,
        private Closure $ip,
        private Closure $newEntry,
    ) {}

    /**
     * {@inheritDoc}
     *
     * @param  array<array-key, mixed>  $context
     *
     * @throws InvalidArgumentException When the action, the subject type or
     *                                  the context is not storable.
     * @throws QueryException When the entry cannot be written.
     */
    public function write(
        string $action,
        string $subjectType,
        ?string $subjectId = null,
        ?int $tenantId = null,
        ?string $reason = null,
        array $context = [],
    ): void {
        $actor = $this->actors->resolve();

        $entry = ($this->newEntry)();

        // The order of this array matters, and will matter more in Phase 3.
        // An encrypted cast reads `key_ref` out of the attributes it is handed
        // to decide which key to use, and `forceFill()` assigns in order, so
        // `key_ref` is set before the first encrypted column rather than after
        // it. Written the other way round, every encrypted column on a Phase 3
        // row would be sealed under the wrong key.
        $entry->forceFill([
            'occurred_at' => CarbonImmutable::now('UTC'),
            'action' => AuditAction::of($action)->value,
            'actor_type' => $actor->type,
            'actor_id' => $actor->id,
            'tenant_id' => $tenantId,
            'subject_type' => self::subjectType($subjectType),
            'subject_id' => $subjectId,
            'key_ref' => self::KEY_REFERENCE,
            'actor_label' => $actor->label,
            'reason' => $reason,
            'context' => AuditContext::of($context)->toArray(),
            'ip' => ($this->ip)(),
        ]);

        $entry->save();
    }

    /**
     * Write an entry, tolerating one failure: the audit table is not there yet.
     *
     * Only `OpenTibbStack\Core\Console\MigrateLandlordCommand` may call this.
     *
     * @param  array<array-key, mixed>  $context
     * @return bool False when the entry was not written because the table does
     *              not exist. True when it was written.
     *
     * @throws QueryException For every other database failure.
     */
    public function writeTolerantly(
        string $action,
        string $subjectType,
        ?string $subjectId = null,
        ?int $tenantId = null,
        ?string $reason = null,
        array $context = [],
    ): bool {
        try {
            $this->write($action, $subjectType, $subjectId, $tenantId, $reason, $context);
        } catch (QueryException $exception) {
            if (MissingTable::caused($exception)) {
                return false;
            }

            throw $exception;
        }

        return true;
    }

    private static function subjectType(string $subjectType): string
    {
        if (mb_strlen($subjectType) > self::SUBJECT_TYPE_MAX_LENGTH
            || preg_match(self::SUBJECT_TYPE_PATTERN, $subjectType) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'An audit subject type is a lowercase slug of at most %d characters, such as [tenant]. [%s] is '
                .'not. It is a kind of thing, not a class name.',
                self::SUBJECT_TYPE_MAX_LENGTH,
                $subjectType,
            ));
        }

        return $subjectType;
    }
}
