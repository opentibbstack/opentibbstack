<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Access;

use OpenTibbStack\Core\Models\Tenant\Role;
use OpenTibbStack\Core\Models\Tenant\RoleAssignment;

/**
 * What one person may do inside one practice (Phase 2 deliverables 6 and 10,
 * decision 0018, task T7).
 *
 * The resolver decision 0018 puts in core: "Core owns the correctness of the
 * resolver and its cache." It is the only code that turns rows into an answer,
 * and both middleware and the gate go through it, so there is one place where
 * "may this person do this here" is decided.
 *
 * ## Two steps, in this order
 *
 *  1. **The central membership.** {@see TenantMembership} is asked first. No
 *     membership row for (identity, tenant) means no permissions, and the
 *     tenant database is never read. This is what makes a dangling
 *     `role_assignments.identity_id` grant nothing (see that class for the
 *     foreign key that cannot exist).
 *  2. **The tenant's own rows.** The assignments for that identity, their roles,
 *     and each role's granted names through `Role::grantedPermissionNames()`,
 *     which filters what is stored through the permission registry so that a
 *     name the installed code no longer offers is dropped rather than resolved
 *     (`RoleGrants`). The union, sorted and deduplicated.
 *
 * Several roles are additive: a person holding `Doctor` and `Tenant Admin`
 * holds the union. There is no deny row and no precedence to get wrong — field
 * level deny is Phase 4 deliverable 8 and decision 0018 builds it "inside the
 * same role model and the same cached resolution, not beside it", which this
 * shape leaves room for and does not pre-empt.
 *
 * ## Memoised for the request, and deliberately not cached further
 *
 * The answer is held per `(tenant key, identity id)` for the life of this
 * instance, so one request that checks four permissions reads the rows once. The
 * key carries the tenant, never a bare identity id: a worker or an Octane-style
 * process serves more than one practice, and an answer filed under a person
 * alone would be handed back inside the next practice.
 *
 * There is **no persistent cache in task T7**, which Max settled: nothing yet
 * writes a role, a grant or a membership — those are tasks T6 and T15 — so a
 * cache entry could not be invalidated by anything, and a permission cache with
 * no invalidation path is a stale grant waiting for the next task. The
 * tenant-prefixed cache arrives with the first writer that can clear it.
 *
 * ## Nothing here reads a role name
 *
 * The answer is permission names and nothing else. A role name never reaches a
 * log line, a message, an audit entry or a context bag (Max's standing rule,
 * recorded in `Role`), so the resolver reads `roles.name` not at all: it reads
 * ids to join on, and grants to return.
 *
 * ## One class, one side
 *
 * It names tenant models only. The landlord half is {@see TenantMembership},
 * which this class holds. See that class for why the split is two classes rather
 * than one with an exemption.
 *
 * Internal (decision 0014 section 3): the models are the published surface, and
 * an application asks this question through the gate — `$user->can(...)` — or by
 * declaring `ots.can:<permission>` on a route.
 */
final class TenantPermissions
{
    /**
     * Resolved answers, keyed by tenant key and identity id.
     *
     * @var array<string, list<string>>
     */
    private array $resolved = [];

    public function __construct(private readonly TenantMembership $memberships) {}

    /**
     * Every permission this identity holds in this tenant, sorted.
     *
     * @param  int  $identityId  Resolved on the server from the authenticated
     *                           user (AGENTS.md rule 17).
     * @param  int|string  $tenantId  The current tenant's key.
     * @return list<string>
     */
    public function granted(int $identityId, int|string $tenantId): array
    {
        $key = $tenantId.'|'.$identityId;

        if (array_key_exists($key, $this->resolved)) {
            return $this->resolved[$key];
        }

        return $this->resolved[$key] = $this->resolve($identityId, $tenantId);
    }

    /**
     * Whether this identity holds this permission in this tenant.
     *
     * @param  string  $permission  A name from a route declaration or an ability
     *                              check. An unknown or malformed name is simply
     *                              not in the resolved list, so it denies.
     */
    public function allows(int $identityId, int|string $tenantId, string $permission): bool
    {
        return in_array($permission, $this->granted($identityId, $tenantId), true);
    }

    /**
     * @return list<string>
     */
    private function resolve(int $identityId, int|string $tenantId): array
    {
        if (! $this->memberships->exists($identityId, $tenantId)) {
            return [];
        }

        // The assignments this person holds here, each with its role, read on the
        // unique key's leftmost column (`identity_id`). The role comes with them
        // rather than being fetched per row, so the read is two statements
        // whatever the number of roles.
        $assignments = RoleAssignment::query()
            ->where('identity_id', $identityId)
            ->with('role')
            ->get();

        $names = [];

        foreach ($assignments as $assignment) {
            $role = $assignment->role;

            if (! $role instanceof Role) {
                // The foreign key makes this unreachable through the database.
                // It is here because `role_id` is nullable to Eloquent's eyes,
                // and a missing role grants nothing rather than throwing on a
                // path that answers every request.
                continue;
            }

            foreach ($role->grantedPermissionNames() as $name) {
                $names[$name] = true;
            }
        }

        $granted = array_keys($names);

        sort($granted);

        return $granted;
    }
}
