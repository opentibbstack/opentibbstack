<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

/**
 * Why a membership was not added (Phase 2 deliverable 1, task T2b).
 *
 * One vocabulary for the three things that have to agree: the writer
 * ({@see AddIdentityMembership}), the sentence an operator reads
 * ({@see MembershipRefused}), and the audit context, which stores the backed
 * value. A message can be reworded; a case cannot, without changing what an
 * audit entry written last month means.
 *
 * Every case means **no membership row exists**. None of them carries an email
 * address: a refusal names rows by `id`, because `identities.email` is
 * classified `encrypted + searchable` (decision 0017) and a refusal message and
 * an audit context are both places rule 11 names.
 *
 * ## Not every refusal has a case here
 *
 * A run that reached nothing has nothing to record and writes no audit entry at
 * all — a tenant argument that matches no tenant, an identity argument that is
 * not an id, an address that failed {@see EmailAddressInput}, a non-interactive
 * run with no identity argument. That is the reading
 * {@see IdentityCreationRefusal} gives for an address that never reached the
 * database, and `ChangeTenantState` for a move that is not a transition.
 *
 * ## Internal, and deliberately not in `Core\Enums`
 *
 * It sits beside the writer rather than in the published enum namespace
 * (decision 0014 sections 2 and 3). Only {@see AddIdentityMembership} and
 * {@see MembershipRefused} name it, both `CoreInternal`, and the reachable entry
 * point for everything outside core is `ots:add-identity-membership`, which
 * prints a sentence rather than handing back a case.
 *
 * The backed values appear in an audit entry's context, so renaming one changes
 * recorded history and is a data question even though it is not a
 * published-surface one.
 */
enum MembershipRefusal: string
{
    /**
     * This identity already belongs to this tenant.
     *
     * The unique index over the pair is what refused it, concurrently and
     * without the application having to be right. The operator is told which
     * row by `id`.
     */
    case DuplicateMembership = 'duplicate_membership';

    /**
     * There is no identity to give a membership to.
     *
     * Two ways in, one case: an `identity` argument naming a row that is not
     * there, which the foreign key refuses with driver error 1452, and a
     * prompted address that matches no identity, which the lookup finds before
     * anything is attempted.
     */
    case IdentityAbsent = 'identity_absent';

    /**
     * The tenant row was gone by the time the lock was taken.
     *
     * The command resolves a tenant, may then prompt for an address, and only
     * then opens the transaction, so the row it named can have been deleted in
     * between. A race rather than a state this can resolve, and nothing was
     * written either way.
     */
    case TenantAbsent = 'tenant_absent';

    /**
     * The tenant's state does not permit a membership being added.
     *
     * `suspended` is a notice page and `exited` admits nothing but the platform
     * admin's exit tools (decision 0008), so neither is a practice anybody may
     * be given access to. Decided from the row read under the lock inside the
     * transaction, never from a row loaded before it.
     */
    case TenantState = 'tenant_state';

    /**
     * The row, or its audit entry, could not be written for some other reason.
     *
     * The two are one case because they are one transaction: an audit write
     * that fails rolls the insert back with it, so "no membership was added" is
     * the true thing to say either way. What the driver reported is carried as
     * a SQLSTATE and an error number and never as its own message (AGENTS.md
     * rules 11 and 12).
     */
    case WriteFailed = 'write_failed';

    /**
     * A one-line explanation, for an operator reading a terminal or an audit
     * entry.
     */
    public function describe(): string
    {
        return match ($this) {
            self::DuplicateMembership => 'that identity already belongs to that practice',
            self::IdentityAbsent => 'there is no such identity',
            self::TenantAbsent => 'the tenant row was gone when the lock was taken',
            self::TenantState => 'that practice\'s state does not permit a membership being added',
            self::WriteFailed => 'the membership row could not be written',
        };
    }
}
