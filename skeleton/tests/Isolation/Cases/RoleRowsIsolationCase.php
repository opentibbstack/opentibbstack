<?php

declare(strict_types=1);

namespace Tests\Isolation\Cases;

use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Models\Tenant\Role;
use Tests\Isolation\IsolationCase;
use Tests\Isolation\IsolationSurface;
use Tests\Support\TenantRoleRowsInTests;

/**
 * Roles and role assignments, through the published tenant models (Phase 2
 * deliverable 6, task T4; AGENTS.md rule 9).
 *
 * The first isolation case that goes through real tenant models rather than a
 * probe table the case built itself. `TenantRowsIsolationCase` keeps its own
 * table and keeps proving that the connection follows the tenant; this one
 * proves it for the models an application will actually use, which is what rule 9
 * asks of every feature that touches tenant data.
 *
 * ## Both tenant models in one case
 *
 * The marker is a role's name, and the role is read back only if it has at least
 * one assignment — so a pass needs the `roles` row **and** the `role_assignments`
 * row to be the current tenant's, and a leak in either table shows up as another
 * tenant's marker. `RoleAssignment` carries no string column of its own
 * (`identity_id` is a central id and `role_id` a local one), so a marker can only
 * reach it through the role it points at.
 *
 * Nothing here names a tenant database, connection, credential or table prefix
 * (AGENTS.md rule 5): the models carry `UsesTenantConnection`, and the fixture
 * writes through them. If the connection has not followed the tenant, the very
 * same read returns the previous tenant's roles.
 *
 * A marker is an opaque harness string, never a person's name and never a real
 * practice role (AGENTS.md rule 11).
 */
final class RoleRowsIsolationCase implements IsolationCase
{
    public function surface(): IsolationSurface
    {
        return IsolationSurface::Database;
    }

    public function name(): string
    {
        return 'roles and assignments through the tenant models';
    }

    public function prepare(Tenant $tenant): void
    {
        // Nothing to do: the tables come from the tenant migrations, which
        // CreateTenant ran inside this tenant's own database while it was still
        // suspended. That is the point — a case that built its own table would
        // not notice a migration that never ran.
    }

    public function write(Tenant $tenant, string $marker): void
    {
        $role = TenantRoleRowsInTests::role($marker);

        // The identity id is the tenant's own key: any integer is legal here,
        // because the identity lives in the landlord database and no foreign key
        // crosses that boundary.
        TenantRoleRowsInTests::assign($role, (int) $tenant->getKey());
    }

    /**
     * @return list<string>
     */
    public function readAll(Tenant $tenant): array
    {
        return Role::query()
            ->whereHas('assignments')
            ->orderBy('name')
            ->pluck('name')
            ->map(static fn (mixed $name): string => (string) $name)
            ->values()
            ->all();
    }

    /**
     * With no tenant current the tenant connection refuses to exist at all: the
     * template in `config/database.php` carries no database name and no
     * credentials, and the resolver throws `TenantDatabaseUnusable` rather than
     * falling back to the landlord connection (task T5b). The throw is the pass.
     *
     * @return list<string>
     */
    public function readWithoutTenant(): array
    {
        return $this->readAll(new Tenant);
    }
}
