# 0005 — A second maintenance-window purpose, for seeding a new tenant's defaults

Status: Accepted, 2026-12-18. Recorded as decision 0019.
Affects: 0008, 0018
Raised by: Phase 2 task T4 (planning), for task T5 and MASTERPLAN Phase 2 deliverable 15 (acceptance check "a tenant created by ots:create-tenant comes out with the three built-in roles, their permissions and no users")

## The problem

`CreateTenant` holds a tenant `suspended` for the whole of its work and activates it
last (step 8). Step 7 seeds the tenant's defaults. From Phase 2 deliverable 15 that
step inserts rows: the three built-in roles and their permission grants.

`TenantWriteGate` refuses every statement but a plain `SELECT` for a tenant whose
state does not permit writes. Inside the schema maintenance window it additionally
permits CREATE, ALTER, DROP, RENAME, an INSERT whose target is the migrator's own
table, a plain single-table DELETE against that table, and the two literal
`SET FOREIGN_KEY_CHECKS` statements. An INSERT into `roles` or `role_permissions` is
none of those, so seeding a suspended tenant is refused today, correctly and by
design.

`TenantMaintenanceKey` has one named constructor, `forTenantSchema()`, and
`skeleton/tests/Architecture/TenantMaintenanceAllowlistTest.php` allows exactly four
files to name the type at all. So the question cannot be answered quietly: whatever
is done here changes an allow-list a reviewer reads.

## Options

**A — seed after activation.** Move step 7 after step 8, so the inserts run against an
active tenant and no window is needed. Rejected. It makes a tenant briefly reachable
with no roles at all, and a seeding failure after activation leaves an active practice
whose every screen denies everybody, with the rollback path already given up. It also
contradicts MASTERPLAN, which orders the steps "runs tenant migrations, seeds
defaults" before the tenant is usable.

**B — seed from a tenant migration.** Put the built-in roles in a migration under
`database/migrations/tenant/`, so the existing schema window covers it. Rejected on
two grounds. The window permits an INSERT only into the migrator's own table, so this
needs the same widening anyway, merely spelled as a migration; and it makes the
built-in role set a historical record that a later release cannot change, when
MASTERPLAN deliverable 15 puts seeding on the tenant-creation path, in code.

**C — a second, narrow maintenance purpose (recommended).** Add one named constructor,
`TenantMaintenanceKey::forTenantSeed()`, and make the gate's window behaviour depend on
which purpose opened it. `during()` currently ignores the key it is handed; it would
read the purpose from it, and the two windows would permit disjoint sets.

## Recommendation: C, under these bounds

1. **One new purpose, one new caller.** `forTenantSeed()` is nameable only by the gate,
   the key itself, the seeding class that `CreateTenant` step 7 calls, and the
   allow-list test. `skeleton/tests/Architecture/TenantMaintenanceAllowlistTest.php`
   is extended with those entries and keeps checking both ways, so an allowance
   nobody uses fails the suite exactly as an unlisted caller does.
2. **INSERT only, and only into the two role tables.** The seeding window permits one
   verb: INSERT. Its target, read as the identifier after `INTO` with any schema
   qualifier it carries, must be `roles` or `role_permissions` and nothing else. Not
   `role_assignments`: seeding creates the built-in roles and their permissions and
   **no users**, which is what MASTERPLAN's Phase 2 acceptance check asks for, so the
   assignments table has no business being writable inside this window. A qualified
   name such as `other.roles` is a different table and is refused, which is the reading
   task T11 already fixed for the migrator's own table.
3. **The plain form only.** No `INSERT ... SELECT`, no `ON DUPLICATE KEY UPDATE`, no
   `REPLACE`, no `INSERT IGNORE`: each of those either reads rows the seeder has no
   business reading or performs an UPDATE under another name. The multi-statement
   refusal applies unchanged.
4. **Nothing else, in either direction.** The seeding window permits no CREATE, ALTER,
   DROP or RENAME — those belong to the schema window — no DELETE, no UPDATE ever, and
   no verb the gate does not name, including the `Other` bucket. The schema window
   gains nothing: it still permits no INSERT into a role table. The two sets are
   disjoint, so neither purpose can be used to do the other's job.
5. **An active tenant is still never restricted**, and the statement policy still runs
   in front of the gate, so the audit log stays append-only inside both windows.
6. **It is not an off-switch.** What runs inside the seeding window is only as safe as
   the seeder being run, exactly as the schema window is only as safe as the migration.
   The bound is the table list and the single verb, both in the gate, both tested.
7. **One published enum gains one case.** `OpenTibbStack\Core\Enums\TenantCreationStep`
   gains one case, `Seeding = 'seeding'`, between `Migrations` and `Activation`. It is
   additive: no existing case changes name or value, and `spendsTheSubdomain()` is true
   for it, as it is for every step after the row insert.

## Impact

- **Security:** widens what a suspended or read-only tenant accepts, from DDL plus the
  migrator's bookkeeping, to DDL plus the migrator's bookkeeping plus a plain INSERT
  into two named role tables. Still no UPDATE, still no DELETE of tenant data,
  still no read of tenant data beyond a SELECT that was always permitted. The widening
  is bounded by a table list in core, not by a caller's argument.
- **Upgrades:** `TenantMaintenanceKey` and `TenantWriteGate` are internal (decision
  0014 section 3), so adding a purpose breaks no published surface and needs no
  version bump. The table list grows only when a later phase has a default to seed,
  and every growth is a visible diff in core plus an allow-list the reviewer reads.
- **Tests:** the allow-list test is extended; the gate gains a case per bound above
  (INSERT into `roles` and `role_permissions` permitted; INSERT into `role_assignments`
  or any other unlisted table refused; schema-qualified name refused;
  `INSERT ... SELECT`, `ON DUPLICATE KEY UPDATE`, `REPLACE`, `INSERT IGNORE` each
  refused; UPDATE and DELETE refused; the schema window still refusing a role-table
  INSERT).
- **If rejected:** task T5 cannot seed from the tenant-creation path, and MASTERPLAN
  Phase 2 deliverable 15 and its acceptance check need a different answer, which means
  reopening option A or B above.
