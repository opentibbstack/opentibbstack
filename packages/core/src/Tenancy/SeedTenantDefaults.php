<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use OpenTibbStack\Core\Access\BuiltInRoles;
use OpenTibbStack\Core\Access\RoleGrants;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\DriverDiagnosis;
use OpenTibbStack\Core\Exceptions\UnknownPermission;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Models\Tenant\Role;

/**
 * Seeds a new practice's defaults: the three built-in roles and their
 * permission grants (MASTERPLAN Phase 2 deliverables 7 and 15, decisions 0004,
 * 0018 and 0019, task T5).
 *
 * This is step 7 of {@see CreateTenant}, which Phase 1 carried as a documented
 * no-op because there was nothing to seed. It is also the **first code in OTS
 * that writes a role row**: task T4 shipped the schema, the models and
 * {@see RoleGrants} and deliberately shipped no writer at all.
 *
 * ## It runs inside a suspended tenant, through a window of its own
 *
 * `CreateTenant` holds the tenant `suspended` until step 8, so {@see
 * TenantWriteGate} refuses every statement but a plain SELECT while this runs.
 * Decision 0019 answers that with a second maintenance purpose,
 * {@see TenantMaintenanceKey::forTenantSeed()}, which permits **one verb into
 * two tables**: a plain `INSERT ... VALUES` into `roles` or `role_permissions`.
 * Not `role_assignments` — seeding creates the roles and their permissions and
 * **no users**, which is what the Phase 2 acceptance check asks for — and no
 * DDL, no DELETE and no UPDATE, ever. This class and
 * {@see TenantMigrations} are the only two that may open a window at all;
 * `skeleton/tests/Architecture/TenantMaintenanceAllowlistTest.php` fails if a
 * third appears.
 *
 * ## Five statements, and why the ids are read rather than returned
 *
 *  1. `SELECT id, name, built_in` for the three names — what is already there.
 *  2. one plain multi-row `INSERT` into `roles` for the names that are missing.
 *  3. the same SELECT again, for the ids the grant rows need.
 *  4. `SELECT role_id, permission` for those roles — what is already granted.
 *  5. one plain multi-row `INSERT` into `role_permissions` for the rest.
 *
 * A multi-row INSERT returns no ids and `lastInsertId()` is one id for a batch,
 * so the ids are read back. Every form that would avoid that read is forbidden
 * by decision 0019: `INSERT ... SELECT`, `ON DUPLICATE KEY UPDATE`, `REPLACE`
 * and `INSERT IGNORE` are each either a read the seeder has no business making
 * or an UPDATE under another name. A plain SELECT was always permitted, so
 * reading is both in bounds and the cheapest answer.
 *
 * ## `built_in` is read, not assumed
 *
 * Statement 1 reads the flag. A row carrying a built-in name with `built_in = 0`
 * is a custom role a practice made, or a hand edit: seeding neither grants onto
 * it nor counts it as its own, it refuses (Max, task T5 review). Unreachable
 * from `CreateTenant`, whose database is new and empty; written now so that no
 * later re-seeding path can be built without it.
 *
 * ## Idempotency is on the unique keys
 *
 * `UNIQUE (name)` on `roles` and `UNIQUE (role_id, permission)` on
 * `role_permissions` are the guard. The reads only keep the common path from
 * throwing; a row that appears between a read and an insert hits the index, and
 * the catch turns that into {@see TenantSeedingRefused} carrying a
 * `DriverDiagnosis` — because MySQL's duplicate-key message is built out of the
 * colliding value, which on `roles.name` is a role name. No `QueryException`
 * from either table is rendered, attached or passed to `report()`.
 *
 * ## Ids only, never a role name
 *
 * Nothing here logs, throws or audits `roles.name`. The three names are code
 * constants and could legally appear, but this is also where a re-seed of
 * custom-named rows would land, so it is ids-only by construction (Max, task
 * T4). Permission names are code constants printed in `CorePermissions.php` and
 * are safe in a context bag.
 *
 * ## It names no connection, database or credential
 *
 * The tenant is made current and given up again in a `finally` — the shape
 * {@see TenantMigrations::runFor()} uses — and every row goes through the
 * model's own connection, `(new Role)->getConnection()` (`AGENTS.md` rule 5).
 *
 * It lives in `Core\Tenancy` because it holds a landlord tenant record and a
 * tenant model together, which is the exemption decision 0014 section 5 grants
 * this namespace and nowhere else.
 *
 * Internal (decision 0014 section 3), and **not sealed** for the reason
 * {@see TenantMigrations} is not: the creation-failure tests substitute this
 * step through the container to prove the rollback path for a step 7 that
 * fails, and there is no test-only branch inside this class.
 */
class SeedTenantDefaults
{
    /**
     * The audit actions this writes. Public because the tests, the audit viewer
     * (Phase 4) and the documentation all name them.
     */
    public const string AUDIT_ACTION_ROLE_CREATED = 'tenant_role.created';

    public const string AUDIT_ACTION_PERMISSION_GRANTED = 'tenant_role.permission_granted';

    /**
     * The audit subject type: a kind of thing, not a class name.
     */
    public const string AUDIT_SUBJECT = 'tenant_role';

    public function __construct(
        private readonly WritesAudit $audit,
        private readonly RoleGrants $grants,
        private readonly TenantWriteGate $gate,
        private readonly DatabaseManager $databaseManager,
    ) {}

    /**
     * Seed this tenant's built-in roles and their grants, or throw having
     * written nothing.
     *
     * @throws TenantSeedingRefused when a built-in name is taken by a custom
     *                              role, or the transaction fails.
     * @throws UnknownPermission when the installed code offers no such
     *                           permission.
     */
    public function seed(Tenant $tenant): void
    {
        $definitions = BuiltInRoles::definitions();

        // Before a tenant is even made current: a disagreement between
        // BuiltInRoles and the permission registry is a fact about the
        // installation, not about this practice, and it must stop the creation
        // rather than seed a grant the installed code does not offer. This is
        // the check RoleGrants::assertRegistered() was written for.
        foreach ($definitions as $permissions) {
            foreach ($permissions as $permission) {
                $this->grants->assertRegistered($permission);
            }
        }

        $tenant->makeCurrent();

        try {
            $written = $this->gate->during(
                TenantMaintenanceKey::forTenantSeed(),
                fn (): array => $this->write($definitions),
            );
        } finally {
            $tenant->forget();
        }

        $this->record($tenant->id, $written);
    }

    /**
     * Write the missing rows inside one tenant transaction, and report what was
     * written.
     *
     * The audit entries are **not** written here: they go to the landlord
     * database, which is a different connection and therefore a different
     * transaction. See {@see record()}.
     *
     * @param  array<string, list<string>>  $definitions
     * @return array{created: array<int, list<string>>, granted: list<array{int, string}>}
     *
     * @throws TenantSeedingRefused
     */
    private function write(array $definitions): array
    {
        $connection = (new Role)->getConnection();

        try {
            /** @var array{created: array<int, list<string>>, granted: list<array{int, string}>} $written */
            $written = $connection->transaction(
                fn (): array => $this->writeRows($connection, $definitions),
            );

            return $written;
        } catch (QueryException $exception) {
            // Never the driver's own exception: its message for a duplicate key
            // on `roles.name` is built out of the colliding role name. See the
            // class docblock.
            throw TenantSeedingRefused::writeFailed(DriverDiagnosis::of($exception));
        }
    }

    /**
     * The five statements, in order. See the class docblock for why there are
     * five.
     *
     * @param  array<string, list<string>>  $definitions
     * @return array{created: array<int, list<string>>, granted: list<array{int, string}>}
     *
     * @throws TenantSeedingRefused
     */
    private function writeRows(Connection $connection, array $definitions): array
    {
        $names = array_keys($definitions);

        $existing = $this->existingRoles($connection, $names);

        $taken = [];

        foreach ($existing as $row) {
            if (! $row['built_in']) {
                $taken[] = $row['id'];
            }
        }

        if ($taken !== []) {
            throw TenantSeedingRefused::builtInNameTaken($taken);
        }

        $present = array_map(static fn (array $row): string => $row['name'], $existing);

        $missing = array_values(array_filter(
            $names,
            static fn (string $name): bool => ! in_array($name, $present, true),
        ));

        $now = CarbonImmutable::now();

        if ($missing !== []) {
            $connection->table(Role::TABLE)->insert(array_map(
                static fn (string $name): array => [
                    'name' => $name,
                    // Written, never defaulted: the column is NOT NULL with no
                    // default precisely so that a writer has to say which kind
                    // of row this is.
                    'built_in' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                $missing,
            ));
        }

        $ids = [];

        foreach ($this->existingRoles($connection, $names) as $row) {
            $ids[$row['name']] = $row['id'];
        }

        $held = $this->heldGrants($connection, array_values($ids));

        $rows = [];
        $created = [];
        $granted = [];

        foreach ($definitions as $name => $permissions) {
            $roleId = $ids[$name] ?? null;

            if ($roleId === null) {
                // Unreachable: the insert above either wrote the row or the
                // unique key refused it, and a refusal is a QueryException.
                // Fail closed rather than write a grant with no role.
                throw TenantSeedingRefused::roleMissingAfterInsert();
            }

            $fresh = array_values(array_filter(
                $permissions,
                static fn (string $permission): bool => ! in_array($permission, $held[$roleId] ?? [], true),
            ));

            if (in_array($name, $missing, true)) {
                $created[$roleId] = $fresh;
            } else {
                foreach ($fresh as $permission) {
                    $granted[] = [$roleId, $permission];
                }
            }

            foreach ($fresh as $permission) {
                $rows[] = [
                    'role_id' => $roleId,
                    'permission' => $permission,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($rows !== []) {
            $connection->table(Role::TABLE_PERMISSIONS)->insert($rows);
        }

        return ['created' => $created, 'granted' => $granted];
    }

    /**
     * The role rows already carrying one of the built-in names.
     *
     * `built_in` is read rather than assumed, and every column is narrowed here
     * rather than by the caller: a driver reports a `TINYINT(1)` as `0` or `1`,
     * and a caller comparing that with `true` would be comparing an int on one
     * driver and a string on another. A row that does not arrive as
     * `(int, string, int|bool)` is not a row this schema can produce, so it
     * **fails closed** rather than being read as "no such role" — which would
     * grant onto a row nobody has looked at.
     *
     * @param  list<string>  $names
     * @return list<array{id: int, name: string, built_in: bool}>
     *
     * @throws TenantSeedingRefused
     */
    private function existingRoles(Connection $connection, array $names): array
    {
        $rows = $connection->table(Role::TABLE)
            ->whereIn('name', $names)
            ->orderBy('id')
            ->get(['id', 'name', 'built_in']);

        $existing = [];

        foreach ($rows as $row) {
            $id = $row->id ?? null;
            $name = $row->name ?? null;
            $builtIn = $row->built_in ?? null;

            if (! is_int($id) || ! is_string($name) || (! is_int($builtIn) && ! is_bool($builtIn))) {
                throw TenantSeedingRefused::roleRowUnreadable();
            }

            $existing[] = [
                'id' => $id,
                'name' => $name,
                'built_in' => (bool) $builtIn,
            ];
        }

        return $existing;
    }

    /**
     * The permissions these roles already hold, unfiltered.
     *
     * Unfiltered on purpose: this answers "is there already a row for this
     * pair", which is a question about the table and not about the installed
     * code. Filtering through the registry here would make seeding try to
     * re-insert a grant the unique key already holds.
     *
     * The grant rows have no model of their own (task T4), so they come back as
     * a query-builder row and each column is narrowed here. A row whose shape is
     * not `(int, string)` cannot be a grant this class wrote and is left out of
     * the answer, which can only make seeding *try* the insert — and the unique
     * key over `(role_id, permission)` is the real guard, so a row that is
     * genuinely there refuses the insert rather than being written twice.
     *
     * @param  list<int>  $roleIds
     * @return array<int, list<string>>
     */
    private function heldGrants(Connection $connection, array $roleIds): array
    {
        if ($roleIds === []) {
            return [];
        }

        $held = [];

        $rows = $connection->table(Role::TABLE_PERMISSIONS)
            ->whereIn('role_id', $roleIds)
            ->get(['role_id', 'permission']);

        foreach ($rows as $row) {
            $roleId = $row->role_id ?? null;
            $permission = $row->permission ?? null;

            if (is_int($roleId) && is_string($permission)) {
                $held[$roleId][] = $permission;
            }
        }

        return $held;
    }

    /**
     * Audit what was written, in one landlord transaction.
     *
     * Written after the tenant transaction commits, because two databases
     * cannot share one — the pattern `AuditLog`'s docblock fixes for exactly
     * this case. `write()` throws, and this lets it through: step 7 then fails,
     * and `CreateTenant` rolls the creation back, which drops the tables and
     * takes the committed role rows with them. No un-audited role row survives
     * (`AGENTS.md` rule 18).
     *
     * A run that wrote nothing — a re-seed of a tenant that already has
     * everything — writes no entry at all. There is nothing to record, and an
     * entry saying so would be an audit of a read.
     *
     * @param  array{created: array<int, list<string>>, granted: list<array{int, string}>}  $written
     */
    private function record(int $tenantId, array $written): void
    {
        if ($written['created'] === [] && $written['granted'] === []) {
            return;
        }

        $this->landlord()->transaction(function () use ($tenantId, $written): void {
            foreach ($written['created'] as $roleId => $permissions) {
                $this->audit->write(
                    action: self::AUDIT_ACTION_ROLE_CREATED,
                    subjectType: self::AUDIT_SUBJECT,
                    subjectId: (string) $roleId,
                    tenantId: $tenantId,
                    context: [
                        'built_in' => true,
                        // Code constants, printed in CorePermissions.php. The
                        // role's own name is deliberately absent.
                        'permissions' => $permissions,
                    ],
                );
            }

            foreach ($written['granted'] as [$roleId, $permission]) {
                $this->audit->write(
                    action: self::AUDIT_ACTION_PERMISSION_GRANTED,
                    subjectType: self::AUDIT_SUBJECT,
                    subjectId: (string) $roleId,
                    tenantId: $tenantId,
                    context: ['permission' => $permission],
                );
            }
        });
    }

    private function landlord(): Connection
    {
        return $this->databaseManager->connection(LandlordMigrations::CONNECTION);
    }
}
