<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

/**
 * Why an identity was not created (Phase 2 deliverable 1, task T2a).
 *
 * One vocabulary for the three things that have to agree:
 * {@see IdentityCreationRefused}, the audit entry's context, and the tests,
 * which assert the case rather than a message.
 *
 * Every case means **no identity row exists**. There is no case for a partial
 * creation, because there is none to have: the row and its audit entry are
 * written in one landlord transaction, so either both landed or neither did.
 *
 * There is no case for an address that failed the edge check. That refusal
 * happens before the writer is called at all — in the console command, from
 * {@see EmailAddressRefusal} — so nothing was attempted, nothing reached the
 * database, and there is nothing to record a reason for. The same reading
 * `TenantStateChangeRefusal` gives for a held migration lock.
 *
 * ## Internal, and deliberately not in `Core\Enums`
 *
 * It sits beside the writer rather than in the published enum namespace
 * (decision 0014 sections 2 and 3). Only {@see CreateIdentity} and
 * {@see IdentityCreationRefused} name it, both `CoreInternal`, and the reachable
 * entry point for everything outside core is `ots:create-identity`, which prints
 * a sentence rather than handing back a case.
 *
 * The backed values still appear in an audit entry's context, so renaming one
 * changes recorded history and is a data question even though it is not a
 * published-surface one.
 */
enum IdentityCreationRefusal: string
{
    /**
     * An identity with that address already exists.
     *
     * One identity per person (decision 0004), and the unique index on `email`
     * is what makes that true concurrently rather than hopefully. The operator
     * is told which row by `id`, never by address (decision 0017).
     */
    case DuplicateEmail = 'duplicate_email';

    /**
     * The row, or its audit entry, could not be written for some other reason.
     *
     * The two are one case because they are one transaction: an audit write that
     * fails rolls the insert back with it, so "the identity was not created" is
     * the true thing to say either way. What the driver reported is carried as a
     * SQLSTATE and an error number and never as its own message, because MySQL's
     * message for a duplicate names the colliding value, which here is an email
     * address (AGENTS.md rules 11 and 12).
     */
    case WriteFailed = 'write_failed';

    /**
     * A one-line explanation, for an operator reading a terminal or an audit
     * entry.
     */
    public function describe(): string
    {
        return match ($this) {
            self::DuplicateEmail => 'an identity with that address already exists',
            self::WriteFailed => 'the identity row could not be written',
        };
    }
}
