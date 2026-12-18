<?php

declare(strict_types=1);

namespace Tests\Support;

use OpenTibbStack\Core\Models\Tenant\Role;
use OpenTibbStack\Core\Models\Tenant\RoleAssignment;

/**
 * Role, grant and assignment rows for a test to work on (Phase 2 task T4).
 *
 * **This is a test fixture, not a writer.** Task T4 ships the tenant role
 * schema and its models and deliberately ships no write path: the first writer
 * is tenant seeding in task T5, and it owes an audit entry for every row
 * (AGENTS.md rule 18), a permission-registry check on every grant
 * (`OpenTibbStack\Core\Access\RoleGrants::assertRegistered()`), and a
 * maintenance-window purpose that proposal 0005 has to grant it first.
 *
 * None of that is here. This class writes rows so that a test has something to
 * read, refuse or fail to see across a tenant boundary. It writes **no audit
 * entry** and checks **no permission name**, which is exactly why it may never be
 * called from shipped code: `tests/Architecture/TestOnlyTenantRoleRowsTest.php`
 * scans `packages/` and `skeleton/app` and fails if anything there names it. Its
 * own name says what it is, and the scan is what keeps that true.
 *
 * ## It names no connection, no database and no credential
 *
 * Every write goes through the models' own connection — `Role` and
 * `RoleAssignment` carry `UsesTenantConnection`, and the grant rows are reached
 * through a role's own connection (AGENTS.md rule 5). A fixture that named a
 * tenant database would prove its own arithmetic rather than the framework's
 * switching, which is the discipline `TenantRowsIsolationCase` already sets.
 *
 * ## Rows carry nothing personal
 *
 * A role name here is an opaque fixture string, never a person's name, not even
 * an invented one (AGENTS.md rule 11), and an `identity_id` is an arbitrary
 * integer: the tenant side carries the central id with no foreign key, so no
 * landlord row has to exist for a row here to be legal.
 */
final class TenantRoleRowsInTests
{
    private function __construct() {}

    /**
     * Insert one role for the current tenant and hand it back.
     *
     * `forceFill()` because nothing on the model is mass assignable, which is
     * the shape the real writer will use too.
     */
    public static function role(string $name, bool $builtIn = false): Role
    {
        $role = new Role;

        $role->forceFill([
            'name' => $name,
            'built_in' => $builtIn,
        ]);

        $role->save();

        return $role;
    }

    /**
     * Grant one permission to one role, with no registry check at all.
     *
     * Unchecked on purpose: several tests need a row holding a name the
     * installed code does not offer, which is the case
     * `RoleGrants::namesFor()` has to fail closed on and which no writer will
     * ever be allowed to create.
     */
    public static function grant(Role $role, string $permission): void
    {
        $role->getConnection()
            ->table(Role::TABLE_PERMISSIONS)
            ->insert([
                'role_id' => $role->getKey(),
                'permission' => $permission,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /**
     * Assign a role to a central identity id.
     */
    public static function assign(Role $role, int $identityId): RoleAssignment
    {
        $assignment = new RoleAssignment;

        $assignment->forceFill([
            'identity_id' => $identityId,
            'role_id' => $role->getKey(),
        ]);

        $assignment->save();

        return $assignment;
    }

    /**
     * Every permission name stored for a role, unfiltered.
     *
     * The raw rows, so a test can tell "the registry filtered this out" from
     * "the row was deleted" — `RoleGrants` never deletes one.
     *
     * @return list<string>
     */
    public static function storedGrants(Role $role): array
    {
        return $role->getConnection()
            ->table(Role::TABLE_PERMISSIONS)
            ->where('role_id', $role->getKey())
            ->orderBy('permission')
            ->pluck('permission')
            ->map(static fn (mixed $name): string => (string) $name)
            ->values()
            ->all();
    }
}
