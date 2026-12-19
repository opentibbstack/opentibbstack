<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Access;

use OpenTibbStack\Core\Models\Landlord\IdentityTenant;

/**
 * Does this person belong to this practice at all (Phase 2 deliverable 1,
 * decision 0004, task T7).
 *
 * The central half of resolving access, and it is asked **first**: before any
 * grant row in a tenant database is read, the landlord database has to say that
 * a membership exists for this identity and this tenant. No membership row, no
 * grants, and the tenant database is not read at all.
 *
 * ## Why the order matters
 *
 * `role_assignments.identity_id` carries a landlord id with no foreign key, and
 * cannot have one: the two rows live in two databases reached by two MySQL
 * accounts, and the tenant's account cannot see the landlord database (decision
 * 0003). Both the migration and `RoleAssignment` record what that costs — "the
 * database cannot tell that an `identity_id` names a real person" — and both say
 * what closes it: "the reader that turns an assignment into access (task T7's
 * gate) resolves the identity centrally first, so a dangling row grants
 * nothing".
 *
 * This class is that first step. An assignment row for an identity that never
 * belonged to this practice, or no longer does, or does not exist, resolves to
 * no permissions, because the question is asked on the landlord side where the
 * answer is a fact and not an uncorroborated id.
 *
 * ## One class, one side
 *
 * It names a landlord model and nothing else. {@see TenantPermissions} names the
 * tenant models and nothing else, and holds one of these. Two statements on two
 * connections, never a join — `ots.landlordTenantMix` refuses one class holding
 * both (decision 0014 section 5), and the exemption for `Core\Tenancy` is not a
 * thing to reach for when two classes do the job.
 *
 * Internal (decision 0014 section 3).
 */
final class TenantMembership
{
    /**
     * Whether this identity holds a membership of this tenant.
     *
     * @param  int  $identityId  Resolved on the server from the authenticated
     *                           user, never taken from input (AGENTS.md rule 17).
     * @param  int|string  $tenantId  The current tenant's key, read from the
     *                                tenant the request was resolved to and not
     *                                from the request.
     */
    public function exists(int $identityId, int|string $tenantId): bool
    {
        // Only the id is selected: nothing here needs the row, which is the
        // shape `AddIdentityMembership` uses for the same question.
        $id = IdentityTenant::query()
            ->where('identity_id', $identityId)
            ->where('tenant_id', $tenantId)
            ->value('id');

        return is_int($id);
    }
}
