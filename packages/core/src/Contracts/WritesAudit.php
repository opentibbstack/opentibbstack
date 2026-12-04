<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Contracts;

/**
 * Writes one entry to the central audit log (AGENTS.md rules 18 to 20,
 * decision 0007, task T-A2).
 *
 * Resolve this from the container and call `write()`. The implementation is
 * `OpenTibbStack\Core\Audit\AuditLog`, which is internal: who the actor is, how
 * the entry is encrypted and which key wrote it are the framework's business,
 * and a caller that had to pass them in could get them wrong.
 *
 * There is no `audit()` global helper. A function cannot be seen by the layer
 * checker (decision 0014 section 2 records that gap for the helpers core does
 * ship), and the one thing every audited write path needs is to be visible to a
 * reviewer as a dependency, not reachable from anywhere by accident.
 *
 * ## Arguments are scalars
 *
 * Every argument here is a scalar, a null or an array of scalars. No model, no
 * value object. Three reasons:
 *
 *  - this interface is published surface and an application implements it, so
 *    its signature must not drag the framework's internals along with it
 *    (decision 0014 section 2);
 *  - `$subjectId` is a string even when the subject's key is an integer,
 *    because later subjects have string keys and a column that changes type is
 *    a data migration;
 *  - `$context` is validated, not trusted: scalars and arrays only, capped
 *    depth, capped size, and keys such as `password` or `token` refused
 *    outright. Handing it a model would mean handing it every attribute of
 *    that model, which is how decrypted personal data ends up in a context bag
 *    (AGENTS.md rule 11).
 *
 * ## Failing is the point
 *
 * `write()` throws when the entry cannot be written, and the caller must let
 * that failure reach the action it is auditing: an audited change that commits
 * without its audit entry is exactly what rule 18 forbids. On the landlord side
 * the two belong in one transaction, so neither lands without the other. The
 * one tolerated exception is the bootstrap case where the audit table does not
 * exist yet, which is `AuditLog`'s business and is not on this contract.
 */
interface WritesAudit
{
    /**
     * Write one audit entry, or throw.
     *
     * @param  string  $action  What happened, as a dotted lowercase action name
     *                          — `tenant.created`, `landlord.migrated`. At most
     *                          64 characters.
     * @param  string  $subjectType  What kind of thing it happened to, as a
     *                               short stable slug rather than a class name,
     *                               so renaming a class is not a data
     *                               migration.
     * @param  string|null  $subjectId  Which one, as a string. Null when the
     *                                  action is about no single record.
     * @param  int|null  $tenantId  The tenant this is about, or null for a
     *                              platform-level action. Resolved on the
     *                              server by the caller, never from input
     *                              (AGENTS.md rule 17).
     * @param  string|null  $reason  The reason a human gave, where the action
     *                               requires one (decision 0008 for tenant
     *                               state changes). Stored encrypted.
     * @param  array<array-key, mixed>  $context  Extra scalars worth recording.
     *                                            Stored encrypted. Validated
     *                                            before it is stored.
     */
    public function write(
        string $action,
        string $subjectType,
        ?string $subjectId = null,
        ?int $tenantId = null,
        ?string $reason = null,
        array $context = [],
    ): void;
}
