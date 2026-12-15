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
 * Thrown when code tries to change the account type on an identity that already
 * exists (Phase 2 deliverable 2, decision 0004, task T2a).
 *
 * An account type is written with the row and never changed. Decision 0004 says
 * the type "decides how someone signs in", so changing one is a privilege change
 * in substance: it would need its own audit action, its own re-authentication and
 * a decision about the records the old type reached. None of those exist in
 * Phase 2, so the operation does not exist either, and the model refuses it
 * rather than leaving the rule in a docblock.
 *
 * ## Two walls, and the gap beside them is known
 *
 * `Identity` refuses the change on its `updating` event and again in
 * `performUpdate()`, which is the method every Eloquent route to an `UPDATE`
 * passes through — including `saveQuietly()` and `updateQuietly()`, which run
 * inside `withoutEvents()` and reach no event at all.
 *
 * Neither covers a query-builder or hand-written `UPDATE`: it never touches the
 * model, `identities` is not a protected table so `StatementPolicy` has nothing
 * to say about it, and there is no MySQL grant to lean on until decision 0007's
 * narrower application account arrives in Phase 4. That gap is asserted as a gap
 * by `AccountTypeSetOnceTest`, in the same spirit as the unknown-value gap
 * `AccountTypeColumnTest` records: the column is a short string and only the cast
 * closes its vocabulary.
 *
 * The audit log is the stronger comparison and the difference is deliberate.
 * `AuditIsAppendOnly` has three walls, the third a MySQL grant, because rule 20
 * is absolute. This has two, because an account-type change is an operation that
 * is *not supported yet* rather than one that must never exist, and the phase
 * that supports it will remove these refusals on purpose.
 *
 * The message carries the row id and nothing else. Not the address beside it,
 * which is `encrypted + searchable` (decision 0017), and not the type being moved
 * from or to — naming those would describe an account in a log line for no gain,
 * since the id is what identifies it (AGENTS.md rule 11).
 *
 * This is published surface: application code may catch it (decision 0014
 * section 2).
 */
final class AccountTypeIsSetOnce extends RuntimeException
{
    /**
     * @param  int|string|null  $id  The identity's key, or null for a row that
     *                               has not been saved.
     */
    private function __construct(public readonly int|string|null $id)
    {
        parent::__construct(sprintf(
            'Refusing to change the account type on identity [%s]: an account type is set once, with the row, '
            .'and is never changed. Changing one is a privilege change in substance (decision 0004) and needs '
            .'its own audit action, its own re-authentication and a decision about the records the old type '
            .'reached, none of which exist in Phase 2.',
            $id ?? 'unsaved',
        ));
    }

    public static function forIdentity(int|string|null $id): self
    {
        return new self($id);
    }
}
