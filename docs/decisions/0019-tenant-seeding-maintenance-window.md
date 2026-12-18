# 0019 — A second maintenance-window purpose, for seeding a new tenant's defaults

Status: Agreed
Date: 2026-12-18
Affects: 0008, 0018

Accepts proposal 0005 (`docs/decisions/proposals/accepted/0005-tenant-seeding-maintenance-window.md`). Raised by Phase 2 task T4, for task T5. It lets `CreateTenant` seed the three built-in roles into a tenant that is still suspended.

## Decision

- Seeding runs inside a second maintenance-window purpose, `TenantMaintenanceKey::forTenantSeed()`, opened only by the seeding class that `CreateTenant` step 7 calls. It is not a change to the schema window.
- The seeding window permits one verb, a plain INSERT, into exactly `roles` and `role_permissions`. It does not permit `role_assignments`: seeding creates no users.
- Not permitted in the seeding window: `INSERT ... SELECT`, `ON DUPLICATE KEY UPDATE`, `REPLACE`, `INSERT IGNORE`, schema-qualified targets, CREATE, ALTER, DROP, RENAME, DELETE, UPDATE, multi-statement input, and any verb the gate does not name.
- The schema window gains nothing. The two windows permit disjoint sets.
- An active tenant is never restricted, and the statement policy still runs in front of the gate.
- `OpenTibbStack\Core\Enums\TenantCreationStep` gains one case, `Seeding = 'seeding'`, between `Migrations` and `Activation`. It is additive, and `spendsTheSubdomain()` is true for it.

## Why

`TenantWriteGate` refuses every statement but a plain SELECT for a tenant that is not active, correctly. Seeding after activation (option A) leaves a reachable tenant with no roles and a failure path with no rollback. Seeding from a tenant migration (option B) needs the same widening and freezes the built-in role set as history. Option C is the narrowest change.

## Rules for coders

- Only the gate, the key, the seeding class and the allow-list test may name `forTenantSeed()`. `skeleton/tests/Architecture/TenantMaintenanceAllowlistTest.php` checks both ways.
- The table list lives in core, in the gate. Growing it needs a new decision.
- The gate tests cover every bound above, including the schema window still refusing an INSERT into a role table.
- A test file that opens the seeding window only to prove its bounds may also name `forTenantSeed()`, if the allow-list test lists it with that reason.

## Consequences

- A suspended or read-only tenant accepts DDL, the migrator's bookkeeping, and a plain INSERT into two named role tables during creation. Nothing else is widened.
- `TenantMaintenanceKey` and `TenantWriteGate` are internal (decision 0014 section 3), so no published surface breaks. The enum case is additive.
- If a later phase has a default to seed, it is a visible diff in core plus the allow-list, and it needs its own decision.
