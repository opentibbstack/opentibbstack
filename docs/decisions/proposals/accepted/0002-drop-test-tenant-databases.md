# 0002 — Let the test harness drop its own throwaway tenant databases

Status: Accepted — Option D, 2026-12-09. No decision file; recorded in this file's Decision section.
Date: 2026-12-08
Affects: no agreed decision file. It changes an invariant stated in `packages/core/src/Database/StatementPolicy.php`, `packages/core/src/Enums/BypassPurpose.php` and `packages/core/src/Exceptions/StatementRefused.php`, and repeated in `packages/core/src/Tenancy/TenantConnection.php`, `CreateTenant.php`, `TenantNames.php`, `packages/core/src/Console/TenantOrphansCommand.php` and `skeleton/README.md`.
Raised by: Phase 1 task T9 (tenant-aware iteration, jobs and schedule)

## The problem

Every test that creates a tenant for real leaves one empty `ots_t_<id>_testing` database on the developer's MySQL server, and nothing in the repository can remove it.

Why each half is the way it is:

- `Tests\Support\CreatesTenantsForReal::prepareRealTenantCreation()` pushes the `tenants` auto-increment to a fresh `random_int(1_000_000, 999_999_999)` in every test, so every tenant gets a database name nothing has used. It has to: `TenantDatabaseProvisioner` refuses a database that already exists, because an existing database is either another tenant's data or an orphan, so a reused name would fail for a reason unrelated to the code under test.
- `cleanUpRealTenants()` drops every table and every MySQL account, and cannot drop the database. `StatementPolicy::guardTheConnection()` refuses `DROP DATABASE` and `DROP SCHEMA` on every attached connection **before** the bypass purpose is consulted, and `BypassPurpose`'s docblock states the invariant: "Multi-statement strings, upserts, dynamic SQL and `DROP DATABASE` stay refused under every purpose."

The reason for that invariant is sound and this proposal does not dispute it: `DROP DATABASE` names no table, so no per-table rule can see which protected tables it destroys.

MASTERPLAN records about 71 leaked databases per full check, measured 2026-12-07. Task T9 adds none — every test it ships works on tenant rows with no database behind them. CI starts from a fresh MySQL server, so this is a development-machine problem only. It costs no data and no privilege; it accumulates clutter, and `scripts/clean-test-databases.ps1` is the manual remedy today, which is also Windows-only while production and CI are Ubuntu.

## Options

### A. Leave it. Clean up with the script

No change to the policy, no proposal, no risk. The clutter stays, the carry-forward stays open to Phase 8, and every contributor has to know about a PowerShell script that does not run on the platform CI uses.

### B. Reuse database names across runs

Blocked. The provisioner refuses an existing database, and making it accept one would change production behaviour to suit a test.

### C. A test-only connection built outside the DatabaseManager

`StatementGuard` attaches through the `ConnectionEstablished` event and a sweep of already-resolved connections, so a connection built outside `DatabaseManager` is never guarded and can run `DROP DATABASE` with no change to core at all. PHPStan does not analyse `skeleton/tests`, so the disallowed-call rules would not block it either.

Rejected. It reaches MySQL with no policy by exploiting an attachment gap, and leaves `StatementPolicy` saying something that is no longer true: the next person to read it would still believe nothing can drop a database.

### D. One narrow, named purpose — recommended

Add `BypassPurpose::TestTenantDatabaseTeardown` and let `StatementPolicy` permit `DROP DATABASE` under that purpose **and that purpose only**, behind every one of these:

- `app()->environment()` must be exactly `testing`;
- the statement must be issued by the one method allowed to issue it, a new `dropTestTenantDatabase(string $database)` in `OpenTibbStack\Core\Database`, reachable only from the test harness and listed in `skeleton/tests/Architecture/BypassAllowlistTest.php` as its third and only new caller;
- the database name must match `^ots_t_\d+_testing$`, checked in PHP before the statement is built and re-checked inside the policy — so the suffix the suite uses to recognise its own playground is the thing that authorises the drop. The same discipline as `Tests\Support\TestRedisKeyspace`, which refuses to delete a Redis key unless the prefix ends in `-testing:`;
- one statement and one only; a multi-statement string is already refused under every purpose;
- `DROP SCHEMA` stays refused, as do `UPDATE`, `DELETE`, `REPLACE` and `TRUNCATE` on a protected table, upserts, dynamic SQL and file transfers. The purpose's `allowedVerbs()` is `[Select, Drop]`, the same as `TestDatabaseRefresh`.

## Recommendation

Option D, and a measured before-and-after count in the task report: the number of `ots_t_%_testing` schemas before a full check and after it, on a clean server, which must be zero after the change.

## Impact on security and upgrades

Small and bounded, and it is worth saying exactly where the boundary is.

- **No production path changes.** Outside `testing` the permission does not exist: the environment check refuses before the name check.
- **No new MySQL privilege is expected to be needed — read from the documentation, not measured.** `skeleton/README.md` records the development grant as `GRANT ALL PRIVILEGES ON ` `` `ots\_%` `` `.* … WITH GRANT OPTION`, and the production provisioning grant as `SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, REFERENCES ON ` `` `ots\_t\_%` `` `.*`. MySQL's database-level `DROP` privilege is what `DROP DATABASE` requires, and `DROP` is in both lists, so no grant should have to change. **This is read from the documented grants and has not been verified against a server:** nothing in task T9 ran such a statement. Confirm it by dropping one throwaway database during the build before relying on this bullet.
- **The blast radius is the name pattern.** `^ots_t_\d+_testing$` cannot match `ots_landlord`, `ots_testing`, `mysql`, a production `ots_t_<id>` (no `_testing` suffix) or any name containing a backtick, a space or a semicolon. A production tenant database is unreachable by construction, not by convention.
- **What it costs:** the sentence "DROP DATABASE stays refused under every purpose" becomes "under every purpose but one, in the testing environment, for one name pattern, through one method". That is weaker, and it is why this is a proposal rather than a commit.
- **What it buys:** a full check that leaves the server as it found it, so a leftover database becomes a signal again rather than noise — which is what `ots:tenant-orphans` reports and what Phase 8's orphan cleanup has to work from.

### Upgrades

`BypassPurpose` is published surface (decision 0014 section 2), so adding a case is additive: existing non-exhaustive `match` expressions over it keep working, and the exhaustive ones in core are updated in the same commit. No migration, no data change, no configuration key. Phase 4 is already expected to add a `BypassPurpose` case for the per-tenant audit table, so the allowlist test gains two entries over the next two phases either way.

## Decision

Accepted: option D. Decided by Max on 2026-12-09. Built in Phase 1 task T9b: BypassPurpose::TestTenantDatabaseTeardown permits one DROP DATABASE IF EXISTS on a backtick-quoted name matching ots_t_<digits>_testing, only in the testing environment, and StatementPolicy re-checks the whole statement. DROP SCHEMA and every other purpose stay refused.