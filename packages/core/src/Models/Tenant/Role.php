<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Models\Tenant;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use OpenTibbStack\Core\Access\RoleGrants;
use Spatie\Multitenancy\Models\Concerns\UsesTenantConnection;

/**
 * One role inside one practice (decision 0004, decision 0018, Phase 2
 * deliverable 6).
 *
 * The first tenant model in OTS. Decision 0004 splits identity from access: the
 * landlord database holds who someone is and which practices they belong to, and
 * each practice's own database holds what they may do there. This model is the
 * second half of that split, and it lives on the tenant connection and nowhere
 * else (AGENTS.md rules 5 and 6). `UsesTenantConnection` takes the connection
 * name from the multitenancy configuration, so the model never follows the
 * default connection and never names a tenant database.
 *
 * ## What this model does not do yet
 *
 * Task T4 ships the schema and the models. Nothing creates, changes or deletes a
 * role: no route, no command, no seeder, no screen. The three built-in roles
 * arrive with tenant seeding in task T5, copy-from-base is task T6, and nothing
 * *checks* a permission until the gate in task T7. A permission that exists and
 * is held by nobody denies everybody, which is the correct state for a schema
 * that ships before its roles.
 *
 * ## The role name never leaves this row
 *
 * `name` is plain, and a custom role name is free text a practice admin typed, so
 * it may hold a person's name. Max accepted that residual for Phase 2 with one
 * standing rule: **a role name never appears in a log line, an exception
 * message, an audit entry or a context bag. Identify a role by `id`.** Nothing in
 * core logs, rethrows or audits a role name, and `TenantRoleNameLeakTest` proves
 * it for every path task T4 ships.
 *
 * One gap is known and is asserted as a gap. MySQL puts the duplicate value into
 * its own `Duplicate entry '...' for key ...` message, so a `QueryException`
 * raised by two roles with the same name carries that name. Task T4 ships no
 * writer, so nothing here catches it; the writer in task T5 or T6 owes a catch
 * that replaces it with a refusal carrying ids only, the shape `DriverDiagnosis`
 * uses for the provisioning path.
 *
 * ## Built-in roles
 *
 * `built_in` marks a row that tenant seeding wrote. In Phase 2 such a role can be
 * **neither renamed nor deleted** (Max, task T4), which is what makes `name` a
 * stable handle and is why there is no slug column. The flag does not mean the
 * row still matches the code: nothing re-seeds an existing tenant, so two
 * practices created either side of a release can hold different grants for the
 * same built-in name. The migration records that as the open question it is.
 *
 * Nothing in this class enforces either rule. The refusals belong to the writer
 * that first changes a role, which is task T6, and putting half a rule here —
 * enforced for Eloquent, absent for the query builder — would read like a
 * guarantee while being a convention.
 *
 * ## Grants are rows, and `RoleGrants` is the door
 *
 * A role's permissions are rows in {@see TABLE_PERMISSIONS} and have no model of
 * their own: the published tenant models are this one and
 * {@see RoleAssignment}, and nothing else (decision 0014 section 1, Max's
 * instruction for task T4). {@see grantedPermissionNames()} is the only reader on
 * this model, and it delegates to {@see RoleGrants}, which filters what is stored
 * through the permission registry so that a name the installed code no longer
 * offers denies rather than resolving.
 *
 * Not final. Published models are the public API (decision 0014 section 1), and
 * an application may extend one. The trade is that the surface named here — the
 * table constants, the relation name `assignments`, the method
 * `grantedPermissionNames` — is frozen, and changing it needs a proposal
 * (AGENTS.md section 10).
 *
 * @property int $id
 * @property string $name never written to a log, a message, an audit entry or a context bag
 * @property bool $built_in true for a role tenant seeding wrote; not renamable or deletable in Phase 2
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Role extends Model
{
    use UsesTenantConnection;

    /**
     * The table name, as one constant rather than a literal repeated in the
     * migration, the models and the tests.
     */
    public const string TABLE = 'roles';

    /**
     * The grants table, named here because the grant rows have no model of their
     * own and this is the role they belong to.
     */
    public const string TABLE_PERMISSIONS = 'role_permissions';

    /**
     * Named rather than inferred, for the reason `Identity` names its own: a
     * subclass in an application would guess from its own class name and find
     * nothing.
     *
     * @var string|null
     */
    protected $table = self::TABLE;

    /**
     * Nothing is mass assignable. `['*']` guards every attribute, including one
     * added by a later migration, so a new column is closed by default rather
     * than open until somebody remembers to list it (AGENTS.md rule 17).
     *
     * Task T4 ships no writer at all. The writer that lands in task T5 fills a
     * new row with `forceFill()` in one file, the way `CreateTenant` fills a
     * tenant and `CreateIdentity` fills an identity, and audits what it wrote.
     *
     * @var array<string>
     */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'built_in' => 'boolean',
        ];
    }

    /**
     * Every assignment of this role, one row per person who holds it.
     *
     * @return HasMany<RoleAssignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(RoleAssignment::class, 'role_id');
    }

    /**
     * The permissions this role holds, as names the installed code offers.
     *
     * Filtered through the permission registry, so a stored name the code no
     * longer knows is **not** returned: the gate then denies, which is the
     * fail-closed direction. See {@see RoleGrants::namesFor()} for what happens
     * to the row and to the operator who needs to know about it.
     *
     * Resolved from the container rather than injected, because a model is
     * constructed by Eloquent and cannot take constructor dependencies. The
     * container holds one `RoleGrants`, which is also what makes its
     * dead-grant report once-per-process rather than once-per-read.
     *
     * @return list<string>
     */
    public function grantedPermissionNames(): array
    {
        /** @var RoleGrants $grants */
        $grants = Container::getInstance()->make(RoleGrants::class);

        return $grants->namesFor($this);
    }
}
