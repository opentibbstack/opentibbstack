<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Models\Tenant;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\Multitenancy\Models\Concerns\UsesTenantConnection;

/**
 * One person holds one role in this practice (decision 0004, decision 0018,
 * Phase 2 deliverable 6).
 *
 * It lives on the tenant connection and nowhere else (AGENTS.md rules 5 and 6).
 *
 * ## There is no `identity()` relation, and that is the design
 *
 * `identity_id` is the `id` of a row in the landlord database's `identities`
 * table. A relation to `OpenTibbStack\Core\Models\Landlord\Identity` would make
 * this class reference a landlord model and a tenant model at once, which the
 * `ots.landlordTenantMix` rule refuses (decision 0014 section 5) and AGENTS.md
 * rule 6 forbids outright. It would also be a relation Eloquent could not load:
 * the two rows live in two databases reached by two MySQL accounts, and the
 * tenant's account cannot see the landlord database at all.
 *
 * So the identity is resolved centrally, by code that holds the landlord side,
 * and the tenant side carries nothing but the id. The code that joins the two is
 * tenancy plumbing in core, which is the one namespace allowed to hold both
 * (decision 0014 section 5).
 *
 * The consequence is recorded rather than left to be discovered: nothing checks
 * that `identity_id` names a real person. MySQL accepts a row for an identity
 * that does not exist, and no foreign key can be added that would refuse it.
 * Nothing in Phase 2 deletes an identity, and the gate (task T7) resolves the
 * identity centrally before it ever reads an assignment, so a dangling row
 * grants nothing. `TenantRoleModelTest` asserts the gap as a gap.
 *
 * ## What this model does not do yet
 *
 * Task T4 ships the schema and the models. Nothing assigns a role: no route, no
 * command, no seeder, no screen, and tenant seeding (task T5) creates the
 * built-in roles and **no users**. A row here is a fact on record, not a decision
 * anything acts on, until the gate reads one.
 *
 * Nothing is mass assignable, and which identity and which role an assignment is
 * for is never taken from input (AGENTS.md rule 17): the task that grants the
 * first one resolves both on the server and audits what it wrote, with the
 * identity id and the role id and no role name.
 *
 * Not final. Published models are the public API (decision 0014 section 1). The
 * table constant and the relation name `role` are frozen surface.
 *
 * @property int $id
 * @property int $identity_id the central identity's id, in the landlord database; no foreign key
 * @property int $role_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class RoleAssignment extends Model
{
    use UsesTenantConnection;

    /**
     * The table name, as one constant rather than a literal repeated in the
     * migration, the role model and the tests.
     */
    public const string TABLE = 'role_assignments';

    /**
     * Named rather than inferred: Eloquent would guess `role_assignments` from
     * this class name and be right today, but a subclass in an application
     * would guess from its own name and find nothing.
     *
     * @var string|null
     */
    protected $table = self::TABLE;

    /**
     * Nothing is mass assignable, for the reason `Role` gives: a column added by
     * a later migration is closed by default (AGENTS.md rule 17).
     *
     * @var array<string>
     */
    protected $guarded = ['*'];

    /**
     * The role this assignment grants.
     *
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }
}
