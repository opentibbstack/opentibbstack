<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Models\Tenant\Role;
use OpenTibbStack\Core\Models\Tenant\RoleAssignment;

/**
 * Tenant migration: which role a person holds in this practice (Phase 2
 * deliverable 6, decisions 0004 and 0018, task T4).
 *
 * ## The identity id crosses a database boundary, so there is no foreign key
 *
 * `identity_id` is the `id` of a row in the **landlord** database's `identities`
 * table. A foreign key cannot span two MySQL databases that are reached by two
 * different accounts, and OTS would not want one even if it could: the tenant's
 * own account can reach only its own database (decision 0003), which is the
 * isolation this platform is built on. The released identities migration already
 * records the other half of this arrangement — "a role assignment there carries
 * this row's `id` with no foreign key back across the database boundary" — and
 * there is no shadow user row in any tenant database.
 *
 * What that costs, stated plainly: the database cannot tell that an
 * `identity_id` names a real person. An assignment for a deleted or imaginary
 * identity is a row MySQL will accept. Nothing in Phase 2 deletes an identity,
 * and the reader that turns an assignment into access (task T7's gate) resolves
 * the identity centrally first, so a dangling row grants nothing. It is a known
 * gap, asserted as a gap by `TenantRoleModelTest`, not a guarantee.
 *
 * ## Deleting a role that someone holds is refused, not cascaded
 *
 * `role_id` restricts on delete, where `role_permissions.role_id` cascades. The
 * two are different questions. A role's grants are part of the role and go with
 * it; a person's access is not, and silently stripping it when an admin deletes a
 * role is how someone loses access with no entry anybody reads. The deletion is
 * refused by the database until the assignments are removed, which the task that
 * ships role deletion (task T6) has to do explicitly and audit.
 *
 * A built-in role cannot be deleted at all in Phase 2 (Max, task T4), so this
 * restriction bites on custom roles.
 *
 * ## Indexes
 *
 * One unique key, `(identity_id, role_id)`: a person holds a role once. Its
 * leftmost prefix is `identity_id`, which is the only read Phase 2 makes —
 * "which roles does this person hold here", asked once per request by the
 * resolver task T7 builds (`OpenTibbStack\Core\Access\TenantPermissions`). This
 * block said task T5 when it was written; T5 built tenant seeding and no
 * resolver, and task T7 corrected the comment and nothing else. The foreign key
 * on `role_id` carries its own index, which answers "who holds this role" for
 * task T6.
 *
 * ## What is deliberately not here
 *
 * No `assigned_by`, no `expires_at`, no suspension flag and no impersonation
 * column. Per-tenant suspension is deliverable 11 and lives on the landlord
 * membership row (`IdentityTenant`, task T15), because it is a fact about access
 * to the practice rather than about one role. Time-limited and break-glass access
 * are Phase 4 deliverable 9. Guessing a shape for any of them here would be
 * building ahead (AGENTS.md rule 1).
 *
 * ## Column classification (AGENTS.md rule 10)
 *
 *  - id: plain. A surrogate record ID, tier C.
 *  - identity_id: plain. A record id, tier C — the searchable handle decision
 *    0016 and the identities migration both name. It says that *someone* holds a
 *    role here; it carries no name, no address and no clinical fact. Resolving it
 *    to a person needs the landlord database.
 *  - role_id: plain. A record id, tier C.
 *  - created_at, updated_at: plain. Timestamps, tier C.
 *
 * ## No write path
 *
 * Task T4 ships this table and its model. Nothing assigns a role: no route, no
 * command, no seeder, no screen, and tenant seeding (task T5) creates roles and
 * **no users**, which is what MASTERPLAN's Phase 2 acceptance check asks for. The
 * task that ships the first writer owes an audit entry carrying the identity id
 * and the role id, and no role name (AGENTS.md rule 18, and Max's rule on role
 * names recorded in `Role`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(RoleAssignment::TABLE, function (Blueprint $table) {
            $table->id();
            // Deliberately not foreignId()->constrained(): the identity this
            // names lives in the landlord database. See the block above.
            $table->unsignedBigInteger('identity_id');
            $table->foreignId('role_id')
                ->constrained(Role::TABLE)
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->timestamps();

            $table->unique(['identity_id', 'role_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(RoleAssignment::TABLE);
    }
};
