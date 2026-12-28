# OpenTibbStack (OTS) — Masterplan

Version 1.0, 15 November 2026. Owner: Max.

This plan turns the agreed decisions in `docs/decisions/` into build phases. Every AI coder must read `AGENTS.md` first. Phases are built in order. A phase is finished only when every acceptance check passes and a human signs it off.

## How to use this plan

1. Pick the lowest-numbered phase that is not signed off.
2. Break it into tasks no larger than one deliverable each.
3. Give each task to an AI coder with: the phase number, the deliverable, and the decision files listed for that phase.
4. The coder follows the workflow in `AGENTS.md` and reports with its template.
5. At the end of the phase, run the phase review (below) before sign-off.

### Phase review

- All acceptance checks pass in CI.
- A reviewer who did not write the code (a human, or a separate AI session with no access to the build conversation) checks the phase against `AGENTS.md` section 3.
- Security-sensitive phases (1, 2, 3, 4, 6, 7, 9, 10) also get a focused security review: tenant isolation, access control, data leakage, key handling.
- Max signs off. The sign-off is recorded in the table at the end of this file.

## Fixed foundations

| Item | Decision | Decision file |
| --- | --- | --- |
| Framework | Laravel 13 on PHP 8.4 | 0001 |
| Licence | MPL 2.0 | 0001 |
| Database | MySQL 8.4 LTS only in v1 | 0001 |
| Hosting | Ubuntu LTS, app server and DB server on a private network | 0002 |
| UI | Blade, Livewire, Tailwind, Alpine, own component set | 0001 |
| Tenancy | One database per tenant, subdomain per tenant, spatie/laravel-multitenancy v4 | 0003 |
| Packaging | Composer packages plus a thin app skeleton | 0009 |

## Release map

| Release | Phases | Contents |
| --- | --- | --- |
| v1.0 | 0 to 5 | Tenancy, accounts and roles, encryption, audit, procedural pages, admin screens |
| v1.1 | 6 | Module system and API |
| v1.2 | 7 and 8 | File storage, tenant exit archive |
| v1.3 | 9 | Patient index, patient portal, third-party access |
| v1.4 | 10 | AI module |

---

## Phase 0 — Foundations

**Goal:** a repo where every later task is checked automatically.

**Decision files:** 0001, 0009.

**Deliverables**
1. Monorepo with the layout in `AGENTS.md` section 9.
2. Thin Laravel 13 skeleton app that loads the core package.
3. Full check command (one command) that runs: code style check, static analysis at a strict level, the test suite, and architecture tests.
4. Architecture tests that enforce: landlord and tenant models never mix, modules never import core internals, no direct use of cryptographic primitives outside the encryption service, no raw SQL concatenation patterns.
5. CI pipeline that runs the full check command on every push and blocks merging on failure.
6. Dependency audit in CI (known-vulnerability scan for Composer and npm).
7. `SECURITY.md` (how to report a vulnerability), `CONTRIBUTING.md`, `CHANGELOG.md`, MPL 2.0 `LICENSE` and file header.
8. Local development guide, including wildcard subdomains for tenants.

**Acceptance checks**
- A fresh clone installs and passes the full check command with one documented sequence of commands.
- A deliberately wrong commit (for example a tenant model importing a landlord model) fails CI.
- Every framework source file has the MPL 2.0 header, checked automatically.

**Out of scope:** any feature code.

---

## Phase 1 — Tenancy

**Goal:** tenants exist, are isolated, and can be created, suspended and resolved by subdomain.

**Decision files:** 0003, 0008, 0002.

**Deliverables**
1. Landlord database with a tenants table: name, subdomain, database name, state, key reference.
2. Tenant resolution by subdomain. Unknown subdomains get a neutral not-found page.
3. Reserved subdomain list (for example `admin`, `api`, `auth`, `www`, `my`) that cannot be used as tenant names.
4. Tenant creation command: creates the database, a MySQL user that can reach only that database, runs tenant migrations, seeds defaults. Fails cleanly and rolls back on error. The "seeds defaults" half of this deliverable is carried forward to Phase 2 deliverable 15: Phase 1 has no tenant models, roles or settings to seed and the tenant migration folder is empty until task T3a, so tenant creation runs the step as a documented no-op (task T6).
5. Per-tenant switching tasks for: database connection, cache, sessions, queues, file storage paths.
6. Tenant-aware queued jobs and scheduled commands, plus a helper to run code for each tenant.
7. Tenant states: `active`, `read-only`, `suspended`, `exited`.
   - `read-only`: every state-changing request is refused with a clear message.
   - `suspended`: a notice page; no logins, no API, no background jobs.
   - `exited`: no access except the platform admin's exit tools.
8. Platform-admin commands to change a tenant's state, with a required reason.
9. Tenant-isolation test suite used by all later phases.

**Acceptance checks**
- Creating two tenants gives two databases, two MySQL users, and each user is refused on the other's database.
- A request on tenant A's subdomain can never read tenant B's rows, cache entries, session, queued job data or files. Each has a test.
- A queued job dispatched in tenant A runs in tenant A after a worker restart.
- In `read-only`, a write attempt through the UI, a procedural page and a model call all fail.
- In `suspended`, login, API and scheduled jobs are all refused.
- Reserved subdomains are refused at creation.

**Out of scope:** user accounts, exit archive (Phase 8).

---

## Phase 2 — Accounts, roles and access

**Goal:** one identity per person, access set per tenant, deny by default.

**Decision files:** 0004, 0007.

**Deliverables**
1. Central identity in the landlord database: logins, credentials, MFA, account type, tenant memberships.
2. Account types: `platform admin`, `practice user`, `patient`, `third party`. Patient and third-party types are created now but get their screens in Phase 9.
3. Central sign-in on one domain, then a handoff token to the tenant subdomain. The token is single-use, short-lived, and bound to one user and one tenant.  The sign-in host, and every other central host (for example the patient portal in Phase 9), must be added to the central hosts that the T5 host gate allows, because a host that is neither the central host nor a tenant gets the neutral not-found page.
4. Tenant picker for users who belong to several tenants.
5. MFA: time-based codes and passkeys. Mandatory for practice users and platform admins. Recovery codes.
6. Roles and permissions stored in each tenant database.
7. Built-in tenant roles: `Doctor`, `Staff`, `Tenant Admin`.
8. Custom roles created by copying a base role and adjusting its permissions.
9. Permission registry: core and (later) modules register their permissions in code.
10. Deny-by-default enforcement for routes, Livewire actions and (Phase 5) procedural pages.
11. User suspension: central (all tenants) or one tenant membership.
12. Impersonation by platform admins: reason required, visible banner, one-click exit, logged under both identities.
13. Session security: idle timeout, absolute timeout, re-authentication for sensitive actions, sign-out everywhere.
14. Login protection: rate limiting, lockout, password rules, breached-password check if a suitable approved package exists.
15. Seed a new tenant's defaults from the tenant-creation path: the built-in roles of deliverable 7 and their permissions, filled into the no-op step that OpenTibbStack\Core\Tenancy\CreateTenant carries from Phase 1 task T6.

**Acceptance checks**
- One user holds different roles in two tenants and sees only what each role allows.
- A route with no declared permission is refused, and CI fails if such a route exists.
- A handoff token cannot be used twice, after expiry, by another user or on another tenant.
- A practice user without MFA cannot reach tenant data.
- A centrally suspended user is refused everywhere. A tenant-suspended user is refused only there.
- Impersonation without a reason is refused. The banner shows on every page while impersonating.
- A copied role starts with the base role's permissions and can be changed without affecting the base role.
- A suspended tenant refuses sign-in at the central login screen and at the handoff-token exchange, not only at the tenancy middleware. (Carried forward from Phase 1, which had no login surface.)
- A tenant created by ots:create-tenant comes out with the three built-in roles, their permissions and no users. (Carried forward from Phase 1 deliverable 4, which had nothing to seed.)

**Out of scope:** field-level permissions and break-glass (Phase 4), patient portal (Phase 9).

---

## Phase 3 — Encryption and search

**Goal:** a stolen database or backup holds no readable personal or clinical data, and staff can still search.

**Decision files:** 0005, 0006.

**Deliverables**
1. Key hierarchy: one master key on the app server outside the web root, one data key per tenant wrapped by the master key, one platform key for central data. Keys are versioned.
2. Encryption service: the only code allowed to encrypt or decrypt.
3. Field classification on every model: `encrypted`, `encrypted + searchable`, `plain`. Unclassified columns are encrypted. A checker fails CI when a `plain` column has no justification.
4. Encrypted attribute support for models and for the procedural DB helpers.
5. Hashed index for exact-match search on `encrypted + searchable` fields.
6. In-memory search service on the app server for partial name search, rebuilt when data changes, never written to disk in readable form.
7. Benchmark of the in-memory search with 100,000 records in one tenant, with results recorded in `docs/`.
8. Key rotation command (new key version, re-encrypt in the background, resumable).
9. Key backup and restore procedure, kept separate from data backups, with a tested restore drill.
10. Server hardening guide: DB server reachable only from the app server, disk encryption, encrypted backups, per-tenant DB users.
11. Data migration on the landlord `tenants` table: add the key-reference columns (key reference and key version, backfilled for existing tenants), and re-wrap `tenants.db_password` and `tenants.name` onto the platform key (decision 0015). `name` gains its cast in the same migration, with no hashed index. A new migration, never an edit to a released one (`AGENTS.md` rule 23). The audit tables are excluded from the re-wrap: audit rows are append-only and never rewritten. New audit rows are written under the platform key and record its key reference, and `APP_KEY` stays configured as a read key (decision 0016). The identities table's `email` column (Phase 2) is re-wrapped onto the platform key in the same migration, with a unique hashed index replacing its unique plaintext index, under the obligations of decision 0017. The identity_totp.secret column (Phase 2 task T12) is re-wrapped onto the platform key in the same migration, with no index, under the obligations of decision 0020.

**Acceptance checks**
- A raw dump of a tenant database contains no readable value from any field classified as encrypted, and a raw dump of the landlord database contains no readable tenant name, no readable identity email, no readable tenant database password, and no readable audit actor label, reason, context or IP address. An automated test scans both dumps for seeded plaintext.
- Tenant A's key cannot decrypt tenant B's data.
- Exact-match search finds a record by ID number, email and phone without decrypting other rows.
- Partial name search returns correct results, and the benchmark result at 100,000 records is recorded. If it misses the agreed response time, stop and raise a proposal for the search-service fallback.
- Key rotation completes on a seeded tenant with no data loss and can resume after being interrupted.
- Restoring keys from the key backup onto a clean server makes a restored database readable.
- No decrypted personal data appears in application logs during the test suite. An automated test checks this.

**Open point for this phase:** the acceptable search response time is not yet set. Ask Max before running the benchmark.

**Out of scope:** file encryption (Phase 7), separate key server (future).

---

## Phase 4 — Audit and security controls

**Goal:** every action is traceable and tampering is detectable.

**Decision files:** 0007.

**Deliverables**
1. Append-only audit log in each tenant database, and a central log for sign-in events and platform-admin actions. Phase 1 task T6 grants each tenant's MySQL account SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX and REFERENCES on its whole database, which cannot satisfy decision 0007's rule that the application's database user cannot update or delete audit rows. This phase closes that, either by revoking UPDATE and DELETE on the per-tenant audit table for that account or by giving the application a second, narrower account, and the tenant-creation provisioner changes with it.
2. Hash chain: each entry includes a hash of the previous entry, so removal or change is detectable. The central log (`landlord_audit`) exists from Phase 1 without chain columns: add nullable `previous_hash` and `hash` to it, and to the tenant audit table, by migration. Write a genesis row. The verifier covers rows from the genesis row forward. Entries written before the genesis row stay unchained (decision 0016).
3. Entry fields: user, role, tenant, impersonator if any, IP address, device and browser, session, time, action, record affected, old and new values (encrypted), reason where required.
4. Automatic audit for model changes, and an explicit audit helper for reads and custom actions.
5. Read auditing for patient data.
6. Chain verification command and a scheduled verification with an alert on failure.
7. Audit viewer for tenant admins (their tenant) and platform admins (central log), with filters.
8. Field-level permissions: a role can be denied specific fields.
9. Break-glass access: optional per tenant, inside one tenant only, reason required, time-limited, tenant admin alerted.
10. Security dashboard: flags weak configuration (for example MFA not enforced, debug mode on, overdue key rotation, failed chain verification).

**Acceptance checks**
- Changing or deleting one audit row by hand makes the verification command fail and names the break point.
- The application database user cannot update or delete audit rows.
- Every action listed in `AGENTS.md` rules 18 and 19 produces an entry. Each has a test.
- An impersonated action records both identities.
- A role denied a field cannot read it through the UI, a procedural page or a model call.
- Break-glass without a reason is refused, expires on time, and alerts the tenant admin.
- Entries written before the genesis row are reported as unchained, not as a break.

**Out of scope:** patient-visible access log (Phase 9).

---

## Phase 5 — Developer layer and admin screens

**Goal:** a developer can build a secure page in MVC or procedural PHP with a few lines.

**Decision files:** 0009, 0001.

**Deliverables**
1. Procedural pages: files in a `pages/` folder served through the Laravel pipeline, never reachable directly. Each page declares its permission in one line at the top.
2. Helper functions for procedural code: current tenant, current user, permission check, DB access with bound parameters, encrypted field access, audit, CSRF, redirects, flash messages.
3. OTS component set: layout, navigation, buttons, forms, tables, modals, alerts, pagination.
4. Theme layer: a theme is a set of Blade layouts and Tailwind tokens. One default theme.
5. Platform-admin screens: tenants (create, change state), central users, central audit, security dashboard. The tenant create flow runs OpenTibbStack\Core\Tenancy\CreateTenant under the narrow provisioning credential of Phase 1 task T6 and never the request-serving credential, so this phase decides where provisioning runs — in the request, in a queued job, or in an operator CLI only — and what the screen does with a failed creation, given that the tenant row and its subdomain are spent and there is no resume path.
6. Tenant-admin screens: users and memberships, roles and permissions, audit viewer, tenant settings.
7. User screens: profile, password, MFA, sessions.
8. Scaffolding commands: new procedural page, new MVC page, new permission.
9. Developer documentation: getting started, building a page both ways, security rules.

**Acceptance checks**
- A procedural page with no declared permission is refused, and CI fails if one exists.
- A procedural page requested by its file path directly returns not found.
- A scaffolded page (both styles) works, enforces its permission, writes audit entries and passes the tenant-isolation test without further edits.
- No admin screen loads third-party assets. An automated test checks this.
- A second theme can be switched on by configuration without changing page code.
- In a read-only tenant, a write attempted from a procedural page is refused by the server and the page shows the read-only message. (Carried forward from Phase 1, which had no procedural page layer.)

**v1.0 release gate:** phases 0 to 5 signed off, an external or independent security review done, upgrade and backup guides written.

---

## Phase 6 — Module system and API

**Goal:** features can be added as modules and used by any app, and apps can use one framework-level API.

**Decision files:** 0009.

**Deliverables**
1. Module contract: manifest (name, version, required core version), service provider, permissions, landlord and tenant migrations, settings, exit exporter.
2. Module discovery through Composer, and per-tenant enable and disable.
3. Module scaffolding command that generates a module with the security wiring and tests in place.
4. API version 1: token-based, tenant-scoped, same permissions as the UI, rate-limited, every call audited.
5. API tokens with scopes, expiry and revocation, managed by tenant admins.
6. API documentation generated from code.
7. A small example module used in tests and docs.
8. Add packages/modules to the PHPStan paths when the first module lands, and ship the ots.moduleBoundary and ots.landlordTenantMix rules from core as a PHPStan extension so apps inherit them (decision 0014).

**Acceptance checks**
- A module disabled for a tenant exposes no routes, pages, permissions or API endpoints there.
- A module without an exit exporter or without tests fails CI.
- An API token for tenant A is refused on tenant B.
- An API call without the needed permission is refused, and both the refusal and successful calls are audited.
- Removing the example module leaves core working and CI passing.
- Every API v1 call to a suspended tenant is refused with a clear error, and the refusal is audited. (Carried forward from Phase 1, which had no API surface.)

---

## Phase 7 — File storage module

**Goal:** encrypted file storage per practice and per patient.

**Decision files:** 0010.

**Deliverables**
1. Storage module using S3-compatible object storage through Laravel's storage layer.
2. Folder layout per tenant, with practice-level and per-patient folders.
3. Files encrypted with the tenant key before upload. Stored names reveal nothing about the patient.
4. Download only through the app, with a permission check and an audit entry. No public or long-lived links.
5. Upload validation: type, size, and content checks.
6. Exit exporter for stored files.

**Acceptance checks**
- An object fetched straight from the storage bucket is unreadable and its name contains no personal data.
- A user without permission cannot download a file, including by guessing identifiers.
- Tenant A cannot reach tenant B's files.
- Every upload, download and delete is audited.

---

## Phase 8 — Tenant exit

**Goal:** a practice that leaves gets a complete, usable copy of its data.

**Decision files:** 0008.

**Deliverables**
1. Exit workflow: move the tenant to `read-only`, run every enabled module's exporter, build the archive, record the handover.
2. Archive contents: all data in open formats, all stored files, and a simple offline read-only viewer.
3. Archive protection: encrypted, with the secret handed over separately.
4. Deletion procedure: manual, two-person, logged, only after export and a grace period. No crypto-shredding.

**Acceptance checks**
- The archive from a seeded tenant, opened on a machine with no network, shows every patient, record and file through the viewer.
- Record counts in the archive match the tenant database for every exported table.
- An exit run with a module that has no exporter is refused.
- Deletion cannot be started by one person alone.

**Open point for this phase:** the length of the grace period is not yet set. Ask Max.

---

## Phase 9 — Patient index, portal and third-party access

**Goal:** a shared, versioned patient demographic record across practices, with the patient in control.

**Decision files:** 0011.

**Deliverables**
1. Patient index module with a central patient database: demographics, contact details, medical aid membership. Nothing clinical or billing.
2. Generated UID for every patient: nine characters in three groups, no look-alike characters, random, check digit.
3. ID number and passport number as attributes. File number unique per patient per practice, format set by each practice, manual entry allowed.
4. Versioned central record: never overwritten. Each tenant keeps its own copy and the version it holds.
5. Pull-through at patient creation only:
   - Staff enter ID or passport number and surname.
   - If both match, the screen says only that details are on file. Other practices are never named.
   - Central details can be viewed and brought in only after the file is created.
6. "Update available" review for linked practices: field-by-field comparison, accept all, some or none. Applies to practice edits and patient edits.
7. Patient portal on its own subdomain: sign in, view and edit demographics, see which practices are linked, see the access log, dispute a link.
8. Patient notification by SMS or email when a practice creates a file.
9. Third-party access: the patient invites a third party, who registers and is linked. Each practice sets what its patients may share. Within that, the patient sets scope and expiry and can delink at any time. Platform admins can view and remove links.
10. Abuse alerts: staff who create then delete files, or trigger many matches.
11. Audited merge tool for duplicate patients.
12. Data model aligned with the FHIR Patient resource.

**Acceptance checks**
- No screen or API lets staff search or browse the central database.
- A number-only match, or a surname-only match, shows no hint.
- Before the file is created, no central detail is returned to the browser. A test inspects the response.
- A practice edit creates a new central version and does not change any other practice's copy until that practice accepts.
- A third party sees only what both the practice setting and the patient's choice allow, and nothing after expiry or delinking.
- Every central read and write appears in the patient-visible access log.
- A merge can be traced and reversed from the audit trail.

**Gate before this phase starts:** Max has the legal check on the POPIA basis for sharing demographics between practices.

---

## Phase 10 — AI module

**Goal:** AI features available to any app through one interface, under the same security rules as a user.

**Decision files:** 0012.

**Deliverables**
1. AI module built on Laravel 13's AI SDK, behind one framework interface: transcribe, analyse, generate.
2. Swappable providers, including self-hosted models, configured per tenant and per feature.
3. Per-tenant toggle for sending patient data to outside providers.
4. AI acts with the calling user's permissions and never more.
5. Every AI call audited: who, feature, provider, records involved.
6. Usage metering per tenant.
7. AI output saved as a draft that a human confirms before it enters a clinical record.

**Acceptance checks**
- With the outside-provider toggle off, no request containing patient data leaves the server. A test asserts this with a fake provider.
- An AI request cannot return data the calling user has no permission to read.
- AI output cannot be written to a clinical record without a recorded human confirmation.
- Usage totals per tenant match the audited calls.

**Gate before this phase starts:** Max has the legal check on sending patient data to outside AI providers, and has decided whether the toggle starts off or on.

---

## Long-term maintenance

- **Versioning:** semantic versioning for core and each module. Public contracts change only in a major version.
- **Laravel upgrades:** plan one Laravel major upgrade a year. Laravel 13 gets security fixes until 17 March 2028.
- **Deprecations:** a contract is marked deprecated for at least one minor release before removal.
- **Security fixes:** released for the current and previous minor version. Process in `SECURITY.md`.
- **Changelog:** every release lists changes, migrations and upgrade steps.
- **Dependencies:** reviewed at each release. New ones need approval (`AGENTS.md` rule 4).

## Open items

| Item | Owner | Needed before |
| --- | --- | --- |
| ~~Name availability: Packagist vendor and GitHub organisation~~ Resolved by decision 0013 (2026-12-01) | Max | Done |
| Domain registration and trademark check for "OpenTibbStack" | Max | v1.0 release |
| Branch protection on `main`: require CI checks before merge | Max | Done when the repo goes public |
| ~~Secrets scan of the full git history before going public~~ History checked 2026-12-02, no secrets found | Max | Done |
| Acceptable search response time for the benchmark | Max | Phase 3 |
| Benchmark in-memory search at 100,000 patients per tenant | Build | Phase 3 sign-off |
| Grace period before tenant deletion | Max | Phase 8 |
| Orphan cleanup tooling. Detection shipped in Phase 1 task T6a as `ots:tenant-orphans` (report-only); cleanup, meaning dropping an orphan schema or account, still needs a proposal, because DROP DATABASE is refused on every guarded connection (task T-A1) and no code path deletes a tenant database (decision 0008). | Build proposes, Max approves | Phase 8 |
| Phase 1 and Phase 2 audit entries are permanently unchained (no hash-chain columns until Phase 4; decision 0016) | Build | Phase 4 sign-off |
| Legal check: sharing demographics between practices (POPIA) | Max | Phase 9 |
| Legal check: patient data to outside AI providers | Max | Phase 10 |
| Outside-AI toggle default for a new tenant | Max | Phase 10 |
| Choice of packages for roles and permissions, field encryption and passkeys | Build proposes, Max approves | Phases 2 and 3 |
| ~~Landlord and tenant migration folders (rule 23)~~ Closed by Phase 1 task T1 (commit d6c9b4c, PR #2). Both folders exist and are in use. The landlord folder, `skeleton/database/migrations/landlord`, holds the released landlord migrations. The tenant folder, `skeleton/database/migrations/tenant`, holds only a tracked `.gitkeep` until the first tenant table lands. The folder names are not literals in application code: they come from `LandlordMigrations::PATH` and `TenantMigrations::PATH`. `skeleton/tests/Architecture/MigrationFolderTest.php` fails the check command if either folder is missing or a migration lands in the root migrations folder. | Build | Done |
| Phase 1 carry-forward checks landed in Phases 2, 5 and 6 | Build | Phase 6 sign-off |
| Tenant MySQL accounts hold UPDATE and DELETE on their whole database (Phase 1 task T6), which decision 0007 forbids for the audit table: per-table revokes or a second application account | Build proposes, Max approves | Phase 4 |
| Where tenant provisioning runs for the platform-admin create screen, given the provisioning credential must not live in the web request environment | Max | Phase 5 |
| Isolation harness is test-only in `skeleton/tests/Isolation`, but Phase 1 deliverable 9 says it is "used by all later phases": modules shipping their own isolation cases (rule 25) need it published from core as versioned surface, which needs a proposal | Build proposes, Max approves | Phase 6 |
| ~~A tenant stays current after its request ends in a long-lived process, because ResolveTenant has no terminate or forget step~~ Closed by Phase 1 task T9: `ResolveTenant` forgets the current tenant on the central-host branch and in a `terminate()` step, so all four registered switch-tenant tasks run their `forgetCurrent()` when a request ends. The T7 tripwire is replaced by three correct-behaviour tests, and five assertions that recorded the defect in passing are inverted — two in the T7 sequence test and three in `SubdomainResolutionTest`, one of which would otherwise have passed vacuously after the fix (`null?->state` is not `Active`) and now reads the state inside the request. The terminate ordering is load bearing and is a property of where the middleware is registered: `bootstrap/app.php` prepends `ResolveTenant` to the global stack, Laravel terminates route middleware first, and `StartSession` is in the `web` group, so a tenant's session is saved under its own prefix before the prefix returns to central; a test asserts that prefix | Build | Done |
| Tenant migrations take no statement-policy bypass today; Phase 4's per-tenant audit table is a tenant migration naming a protected table, so it needs a new BypassPurpose case (published surface, proposal required), a BypassKey holder in TenantMigrations, and a third entry in BypassAllowlistTest | Build proposes, Max approves | Phase 4 |
| ~~`ots:migrate-tenants` runs on active and read-only tenants by default (decision 0008 is silent; suspended and exited are opt-in), so a resumed tenant can be behind on schema: the T11 state command must bring a tenant's schema up to date before it serves requests. The T8 lock stops two runs racing, not schema drift on a resumed tenant, which is still T11's. Task T10 makes the schema migration the one tenant-database write permitted for a non-active tenant, through a maintenance window only `OpenTibbStack\Core\Tenancy\TenantMigrations` may open, so T11's resume path has exactly one way in~~ Closed by Phase 1 task T11: `ots:set-tenant-state` runs a resumed tenant's pending migrations through the T10 maintenance window while the row still holds the state it is leaving, and writes the new state last. Writing the state is the only thing that admits work, and all three admission points read the landlord row for their own unit of work with no cache: `SubdomainTenantFinder` then `ResolveTenant` for a request, `MakeQueueTenantAware` then `TenantJobGate` for a job, `TenantSelection` then `TenantIteration` for a scheduled turn. Which moves migrate is one derived predicate over `TenantWorkStates` (the source state admits no work and the target state does), so `active` to `read-only` never runs DDL on a tenant that is still serving. Every change holds `ots:lock:migrate-tenants` with no flag to skip it, and because one tenant is one unit of work with no refresh point inside it, ownership is re-checked after the migration and before the state is written. An unreachable database, a failed migration and a lost lock each leave the old state, write `tenant.state_change_failed` and exit non-zero | Build | Done |
| ~~The platform-wide tenant migration lock is opt-in and per host (file cache driver), so two app servers or a forgotten flag can migrate one tenant database twice~~ Closed by Phase 1 task T8: the lock is mandatory with no flag, lives on a dedicated unprefixed Redis store with one platform-wide key per command (`ots:lock:migrate-tenants`, `ots:lock:migrate-landlord`), is owner-checked, is refreshed between tenants, and both commands refuse and exit non-zero when Redis is unreachable rather than running unlocked. `--isolated` and `Isolatable` removed from both commands | Build | Done |
| ~~No per-tenant migration status or rollback command; "which tenants are behind" is a report of the same shape as the T6a orphan detector and is not built in T3a. T12 reuses the T6a `OrphanReport` table and JSON shape rather than inventing a new one.~~ Closed in part by Phase 1 task T12: the status half is delivered as `ots:tenant-status`. The rollback half is not built. `skeleton/README.md`, "Undoing a Phase 1 change", says what an operator can and cannot undo, and a per-tenant rollback command moves to the phase that ships the first tenant migration. | Build proposes, Max approves | The phase that ships the first tenant migration |
| Redis is a hard dependency of the full check command from Phase 1 task T8, widened by task T9: the cache, session, migration-lock and queue tests fail rather than skip when it is absent, so a contributor machine and every CI job need a running Redis. Task T9 also moves `QUEUE_CONNECTION` in `skeleton/phpunit.xml` from `sync` to `redis`, because the sync driver has no queue at all and the queue isolation case would have had nothing to read | Build | Done, documented in skeleton/README.md and .github/workflows/ci.yml |
| Closed by Phase 1 task T9b (accepted proposal 0002, option D): the suite drops the `ots_t_%_testing` databases it creates. `BypassPurpose::TestTenantDatabaseTeardown` lets `OpenTibbStack\Core\Database\TestTenantDatabaseTeardown` run one `DROP DATABASE IF EXISTS` on a backtick-quoted name matching `ots_t_<digits>_testing`, in the `testing` environment only, re-checked as a whole statement in `StatementPolicy` and listed as the third caller in `BypassAllowlistTest`; the harness drops each database in `cleanUpRealTenants()`, and a per-process registry of the databases this test process created or allocated ids for is drained in `Tests\TestCase::tearDown()`, so a passing or failing test leaves none (about 71 per full check before, measured 2026-12-07; 0 after, measured 2026-12-09). `DROP SCHEMA`, every other purpose and every non-testing environment stay refused; a run killed hard still needs `scripts/clean-test-databases.ps1`, and `ots:tenant-orphans` still reports leftovers | Build | Done |
| How queue workers are started per tenant. Phase 1 task T9 makes a job's queue name carry its tenant (`ots-t-<id>`, lane `ots-t-<id>:<lane>`, central work on `ots-central`), which is what AGENTS.md rule 8 asks for, but a worker has to be told which queues to consume and Laravel's Redis queue polls a comma-separated `--queue=` list in order. With tenants in the hundreds (decision 0015) that is either hundreds of worker processes or a long list polled per job. A plain `queue:work` with no `--queue` reads the central queue and never a tenant's, so Phase 1 starts no worker and nothing is blocked today; whoever ships the worker deployment decides, and if the answer is shards rather than one queue per tenant, `OpenTibbStack\Core\Tenancy\TenantQueue` changes with it | Max, with Build | the first phase that deploys a queue worker |
| Publish the tenant-iteration surface as versioned API. Phase 1 task T9 ships `OpenTibbStack\Core\Tenancy\TenantIteration`, `TenantSelection`, `TenantWorkStates` and `OpenTibbStack\Core\Console\RunsForEachTenantCommand` as core internals (decision 0014 section 3). `TenantIteration` is used by scheduled per-tenant commands through `RunsForEachTenantCommand`; `ots:migrate-tenants` uses `TenantSelection` only, because it keeps its own loop for the migration-lock refresh between tenants. Decision 0003 says cross-tenant reports "need the tenant-iteration helper" and AGENTS.md rule 7 says code running for several tenants "must use the framework's tenant-iteration helpers", so a module cannot obey either until the surface is reachable — which Deptrac forbids for `CoreInternal`. Same problem and same phase as publishing the isolation harness, and needs a proposal for the contract shape | Build proposes, Max approves | Phase 6 |
| A failed job's payload is stored in the landlord database. `queue.failed.database` resolves to the landlord connection and `queue.failed.table` is `failed_jobs`, so when a tenant's job fails its serialised constructor arguments land in the central database, which every tenant's request-serving credential can read — against AGENTS.md rule 8 ("queues … are always tenant-scoped") and rule 11. Phase 1 has no patient data, and Phase 1 task T9 documents the rule in `skeleton/README.md` that a job's arguments are record ids and never personal or clinical data, which is the mitigation today. Note also that the row is written by `Illuminate\Queue\Console\WorkCommand`, not by `Job::fail()`, so the failed-job store is a `queue:work` concern. The decision — move `failed_jobs` per tenant, encrypt the payload, or keep the documented rule and enforce it with a check — belongs to the first phase that queues work over tenant records | Build proposes, Max approves | Phase 4 or Phase 6, whichever first queues tenant data |
| A suspended tenant's notice page confirms that a subdomain exists, where the neutral not-found page deliberately does not: decision 0008 requires a notice page for suspended, so Phase 1 task T10 serves 503 with `Retry-After` and no practice name (decision 0015) for suspended and keeps the neutral 404 for exited, accepting the oracle for one state only. Whether a platform admin should be able to hide a suspension behind the 404 belongs with the platform-admin screens | Max | Phase 5 |
| Phase 1 deliverable 7's acceptance checks name login and API refusals, and Phase 1 ships neither surface (MASTERPLAN already carries both forward, to Phase 2 for the login screen and handoff exchange and to Phase 6 for API v1). Task T10 proves them with probe routes registered inside `skeleton/tests/Feature/TenantStateMatrixTest.php` — one in an `api/*` group, one standing in for the login screen — so what is proven is that the global middleware answers before any handler is entered, not that the real surfaces refuse. The real refusals stay owed by those phases. Half closed by Phase 2 task T10: the handoff exchange is the real login surface the Phase 2 half of this row was owed, and it refuses a suspended and an exited tenant in its own admission check and not only in the global host gate, proven by suspending the tenant between the issue and the exchange and by a unit-level call to OpenTibbStack\Core\Identity\HandoffAdmission; the API v1 half stays owed by Phase 6 | Build | Phase 2 and Phase 6 |
| A refused write on a tenant whose state refuses writes is audited centrally as `tenant.write_refused` by the T10 write gate, once per unit of work (one request, one job, one tenant's turn in a per-tenant command), carrying the statement verb, the state and the tenant id and nothing from the statement itself (AGENTS.md rules 11 and 12). The Phase 4 audit viewer must list it beside `tenant.job_refused` from task T9 | Build | Phase 4 |
| ~~A tenant state change does not interrupt work already admitted: task T10 reads the state once per unit of work (per request in `OpenTibbStack\Core\Tenancy\SubdomainTenantFinder`, per job in `MakeQueueTenantAware`, per tenant turn in `TenantIteration`), so a request or job in flight when a practice moves to read-only or suspended finishes its writes and the next one is refused. A hard stop mid-flight needs the state command to signal running workers, which is task T11's decision and its own decision file if Max wants one~~ Closed by Phase 1 task T11 as a build choice Max approved on 2026-12-10: admission time only, no mid-flight stop. A unit of work is bounded and short, its writes were legitimate when it was admitted, and interrupting one mid-transaction would leave half-finished work in a practice's database. The alternatives, a Redis halt set consulted per write statement or refreshing the tenant row inside the write gate, each put a per-statement dependency on the write path whose own failure mode is to refuse or to permit every write on the platform. A break-glass "stop this practice now" is a different feature, is not asked for by decision 0008, and still needs its own decision file | Build | Done |
| The tenant state transitions beyond decision 0008's three named moves (`read-only` to `active`, and the two resume moves `suspended` to `read-only` and `suspended` to `active`) are a task T11 build choice recorded in `OpenTibbStack\Core\Tenancy\TenantStateTransitions` and `skeleton/README.md`, not in a decision file. Decision 0008 names only `active` to `read-only`, `read-only` to `suspended` and `read-only` to `exited`, and says nothing about resume or about re-entry from `exited`, which T11 refuses. The set fixes the order the states are passed through; it does not limit how quickly an operator passes through that order, since two commands in a row do. Ratify it in a decision file before the platform-admin screens put these moves in front of an operator | Max | Phase 5 |
| The file storage path does not follow a tenant, so the Phase 1 acceptance check that a request on tenant A can never read tenant B's files has no test. It is recorded as a pending surface in the test-only isolation registry (`skeleton/tests/Isolation/IsolationRegistry.php`) with a witness asserting that no storage switch task is registered, that the default disk is shared and that no tenant disk is configured, so wiring the surface without an isolation test fails the suite | Build | Phase 7 |
| The Phase 1 acceptance check that a queued job dispatched in tenant A runs in tenant A after a worker restart is proven in one process: the current tenant is forgotten between dispatch and run, and the job is then processed through Laravel's own worker, which is the state a fresh worker is in (`skeleton/tests/Feature/TenantJobTenancyTest.php`). No test starts a second operating system process, so a defect that only appears across a real restart would not be caught | Build | The first phase that deploys a queue worker |
| The Phase 1 acceptance check that a write through a model call fails in a read-only tenant is proven at the connection, where the write gate refuses every write path at once, and not through an Eloquent tenant model, because Phase 1 has no tenant models and `TenantModelCoverageTest` pins that there are none. The model-level proof arrives with the first tenant model | Build | Phase 2 |
| Tenant connections have no configured connect timeout, so the driver default applies. A refused or denied connection fails immediately and only a host that never answers waits, so the worst case for the schema column of `ots:tenant-status` is the number of tenants whose host never answers multiplied by the driver default. A bounded timeout, for example `PDO::ATTR_TIMEOUT` driven by an env setting on the tenant connection template in `skeleton/config/database.php`, should be decided when the deployment topology is known | Max | First production deployment |
| ~~Deptrac analyses classes only and does not read the skeleton's `bootstrap/`, `config/`, `routes/` or `database/`, so logic placed in a route closure or a config file can reach `CoreInternal` and no checker objects (Phase 1 security review). `bootstrap/app.php` and `config/multitenancy.php` reach it on purpose. A test that fails the check command when a file under `routes/` or `config/` names a `CoreInternal` class outside a short reviewed list belongs with the Phase 2 deny-by-default route check~~ Closed by Phase 2 task T7: `RoutesConfigCoreInternalTest` scans `bootstrap/`, `config/` and `routes/` for `CoreInternal` class names outside a reviewed allow-list (`bootstrap/app.php`, `config/multitenancy.php`, `config/queue.php`) and fails the check command | Build | Done |
| `StatementPolicy` finds a protected table by matching its name in the statement, and a landlord migration may run CREATE and RENAME, so `create view v as select * from landlord_audit` followed by `update v ...` could change audit rows without naming the table. Whether MySQL treats that view as updatable was not tested. The Phase 4 database-level grant closes it, and Phase 4 should also refuse CREATE VIEW and RENAME TABLE that touch a protected table, with a test (Phase 1 security review) | Build proposes, Max approves | Phase 4 |
| Phase 2 deliverable 10 names Livewire actions, but Livewire is not installed and the OTS component set is Phase 5. Phase 2 enforces deny-by-default for routes and controllers, and the Livewire hook arrives with Livewire in Phase 5 | Build | Phase 5 |
| Low findings from the Phase 1 security review, accepted for now: `TenantSelection` and `ots:set-tenant-state` echo the raw operator argument to the terminal without stripping control characters; `skeleton/.env.example` is a local profile with `APP_DEBUG=true` and `LOG_LEVEL=debug` and `composer setup` copies it, so the deployment guide must give a production profile; the suspended notice page (503, Retry-After 3600) is distinguishable from the landlord-outage 503 (Retry-After 60), which decision 0008 accepts but does not state | Build proposes, Max approves | Phase 5, v1.0 release gate |
| Exceptions reported to the log through `report()` still carry the database host, port and name, because Laravel appends them to every `QueryException` message whatever the masking option says. Bindings have been masked on all three connections since T12b. Log access and retention must be set when the deployment topology is known | Max | First production deployment |
| The architecture rule "no permission literal outside the registry" is deferred from Phase 2 task T7 to Phase 5. Two places legitimately hold a literal today (`CorePermissions`, `BuiltInRoles`) and route declarations are a third, so the rule would be an allow-list every later task edits, while the failure it targets (a misspelt or unregistered name) is already caught because the route-table check resolves every declared name through `PermissionRegistry::has()`. Revisit when the Phase 5 screens exist | Build | Phase 5 |
| Laravel's default `/storage/{path}` routes (GET and PUT over the private disk) were undeclared and reachable since the Phase 0 skeleton. Phase 2 task T7 turned them off (`filesystems.disks.local.serve` is false). File serving is Phase 7 (decision 0010), and its routes must each declare an access rule | Build | Phase 7 |
| ~~A refused sign-in attempt writes no audit entry. Phase 2 task T9 ships central sign-in and audits identity.password_set, identity.password_verified and identity.signed_out only. Decision 0007 does not require auditing a refusal and AGENTS.md rule 18 names a login, not a refused one, so nothing is bent; the reason for leaving it out is that an unauthenticated POST appending to an append-only table, with no rate limit, is an unbounded growth path, and the table is never pruned by design. Task T18 owns the failed-attempt record together with the rate limit and the lockout counter that make it bounded~~ Closed by Phase 2 task T18, PR A1: a refused sign-in attempt is now recorded, and the record is bounded by its shape rather than by anything pruning it afterwards. One audit entry is written when a wait starts or grows, never one per attempt, and no entry at all is written for an address that holds no account. `tests/Feature/Identity/LoginAuditBoundTest.php` measures both. | Build | Done |
| OTS has no password reset flow, and no Phase 2 deliverable asks for one. Phase 2 task T9 ships the first credential as ots:set-identity-password, prompted at a terminal with the hidden-input fallback switched off and never passed as an argument. It also neutralises the stock passwords broker in config/auth.php, which named a password_reset_tokens table no migration creates: the framework merges its own default back in when the key is deleted, so the entry is set to a null broker and Password::broker('users') now throws a clear "not defined" error. A self-service reset needs a configured mailer, a token table, throttling, its own audit actions and a decision on whether a reset may bypass MFA; until one exists, an operator resets a password with that command | Build proposes, Max approves | Phase 5, with the user screens (deliverable 7) |
| identity_totp.secret (Phase 2 task T12) is encrypted under the application encrypter with a nullable key_ref, as decisions 0016 and 0020 define. Phase 3 deliverable 11's data migration must re-wrap it onto the platform key alongside tenants.db_password, tenants.name and identities.email, with no index, and its dump-scan acceptance check must look for a seeded TOTP secret | Build | Phase 3 |
| ~~Deliverable 5 names recovery codes and no file assigns them to a task. Phase 2 task T12 ships time-based codes and task T13 passkeys; recovery codes and MFA enforcement are both task T14, which is also the task that turns the pending second-factor state into a sign-in on the central host. Nothing before T14 signs anybody in on the central host~~ Closed by Phase 2 task T14: PR A ships the sign-in and the guard boundary (decision 0022), PR B ships ten single-use recovery codes per identity and the audited operator reset (decision 0023), and a sign-in is not completed while the identity holds no unused code. | Build | Done |
| ~~The second-factor code endpoint is unthrottled until task T18. Six digits with a one-step window either side is three valid codes in a million, refreshing every 30 seconds, so an attacker who holds a correct password can brute-force the factor given enough requests, because an expired pending session is replaced by signing in again with the same password. The ten-minute pending window that PendingSecondFactor enforces from task T12 limits how long one session stays usable; it does not limit the number of attempts. The rate limit, the lockout counter and the failed-attempt record are task T18, a refused code is not audited until then for the reason task T9's row gives, and nothing from Phase 2 is to be released before T18 ships~~ Closed by Phase 2 task T18, PR A1: the second-factor code endpoint is behind one wait counter per account, resolved on the server, shared by the authenticator code, the passkey assertion, the recovery code and both re-authentication routes. A correct password clears none of it, so replacing an expired pending session by signing in again with the same password buys no further guesses. Three free attempts, then one, two, four, eight and fifteen minutes. | Build | Done |
| ~~A person's first time-based factor is enrolled from the password-only pending session (Phase 2 task T12), so whoever holds the password before the first enrolment can enrol their own authenticator and pass the second step. Operators set the first password with ots:set-identity-password, and the practical control is to have the person enrol immediately after the password is handed over. Task T14 decides whether first enrolment needs a stronger proof, for example a code issued by an operator; until then this is accepted~~ Decided by Phase 2 task T14, PR B (decision 0023 section 10): accepted for Phase 2, with four controls rather than an operator-issued code — a ten-minute window, a credential version on `identities` raised in SQL by `ots:set-identity-password` and `ots:reset-identity-factors` that refuses every pending session opened before the change at every step which shows or stores a factor secret, creates or spends a recovery code or completes a sign-in, a lock on the identity row taken by the enrolment screen before it creates the factor row so a stale session cannot plant a secret it knows, and the discarding of an unconfirmed `identity_totp` row whenever a password is set or a passkey is stored; the accepted residual is that an unconfirmed secret is still shown again to any session holding the current password, because the enrol screen deliberately returns the same secret until enrolment is confirmed, so the practical control is unchanged. | Build | Done |
| The Phase 4 security dashboard surfaces identity.passkey_counter_regressed (Phase 2 task T13) beside tenant.write_refused and tenant.job_refused. It is the only audited refusal in Phase 2, written only after a valid signature over a live challenge, so producing one needs the credential's private key; it is bounded by possession of that key, not by real use | Build | Phase 4 |
| ~~Passkeys are off by default (OTS_PASSKEYS, Phase 2 task T13). Turning them off while an identity holds only passkeys leaves that person unable to complete sign-in until an operator resets the factor, and no operator command exists yet. Recovery codes and an audited operator reset for both factor types are task T14~~ Closed by Phase 2 task T14, PR B: such an account with at least one unused recovery code lands on the recovery screen (`ChoosesSecondFactor::DESTINATION_RECOVERY`, accepted proposal 0006) and is offered authenticator enrolment after a recovery pass, while an account with no unused code still reaches the "not available" page and `ots:reset-identity-factors` is the way back. | Build | Done |
| ~~Task T14 decides that somebody may be signed in from the pending identity, the second-factor pass time, the pass method and the pass identity, and refuses unless the pass identity equals the pending identity (decision 0021 section 6). It must read the pass only through PendingSecondFactor, never from the raw session keys. It also decides what happens to a first factor enrolled from a password-only session~~ Closed by Phase 2 task T14: PR A for the decision and the raw-key pin in `tests/Architecture/GuardCallBoundaryTest.php`, PR B for the first-factor question (decision 0023 section 10), and `complete()` now also refuses a pending session whose credential version differs from the row and one holding no unused recovery code, ending and auditing the session itself on every refusal but the second of those. | Build | Done |
| The audit actor label for a signed-in person is `identity:<id>` and never the email address (Phase 2 task T14, decision 0022 section 2). The released identities migration's docblock says at line 33 that the audit actor label uses the address, which is wrong from task T14 onward; `AGENTS.md` rule 23 forbids editing a released migration, so decision 0022 is the record. The impersonation half of that sentence is still open and belongs to task T16, which may need a second field | Build | Phase 2 task T16 |
| A queued job's audit entries are written as a `cli` actor labelled with the operating-system account, because `queue:work` runs in console and `ActorResolver` checks the console ahead of the guard (Phase 2 task T14). A job dispatched by a signed-in person is therefore not attributable to that person. Attributing it means the job carrying its actor, which is a serialisation decision alongside the failed-job payload row | Build proposes, Max approves | The first phase that queues audited work |
| ~~Nothing can end a session that is already signed in. Phase 2 task T14 ships the first code that signs anybody in, with no session index and no sign-out everywhere, and Laravel's AuthenticateSession middleware is not in the stack, so a session stays valid until it expires however the account changes. Task T17 (deliverable 13) owes sign-out everywhere, the idle and absolute timeouts and re-authentication for sensitive actions. The second half of task T14 has now shipped and depends on it: `ots:reset-identity-factors` nulls the password, deletes every factor and every recovery code and raises `identities.credential_version`, which takes the account back from the next sign-in onward and does nothing about a session already signed in, and task T17 reuses that column.~~ Closed in part by Phase 2 task T17, PR A: a signed-in session is stamped with the credential version read under the lock in the sign-in transaction, and `OpenTibbStack\Core\Identity\EnforceSessionLifetime` compares it on every request against the identity row the guard loads anyway, so both operator commands now reach a session that is already signed in, on every host, with no session index and no extra query. The idle timeout (60 minutes), the absolute timeout (12 hours, measured from the central sign-in and carried on the handoff token row) and one sign-out control that ends every session of the account ship with it. AuthenticateSession is still not in the stack and will not be: it types a guard contract and calls `logoutCurrentDevice()`, which breaks decision 0022 section 1, and it returns early when the password hash is null, which is exactly what `ots:reset-identity-factors` leaves behind. Closed by Phase 2 task T17, PR B, for the central host: `Identity\RequireRecentFactor`, alias `ots.recent`, refuses a signed-in session whose last authenticator-app or passkey pass is older than 300 seconds, answering a browser with a 303 to `GET /re-authenticate` and a JSON client with 403, and the pass is recorded under a fourth session vocabulary `ots.recent_*` bound to the signed-in identity, dated from the moment the factor was checked rather than from the Continue press, compared against `identities.credential_version` under a lock on the identity row and audited as `identity.reauthenticated` in the same transaction as the conditional write that makes the credential single use. A recovery code never counts. Nothing opens, ends or extends a session and no guard call is added. The shared halves of a code attempt and of an assertion moved to `Identity\TotpAttempt` and `Identity\PasskeyAssertion` so that there is one comparison and one replay rule rather than two. | Build | Done, central host only (decision 0026 section 13) |
| ~~A reset that commits between the audit commit in `Identity\SignInSession::complete()` and `Auth::login()` still signs somebody in (Phase 2 task T14, PR B, decision 0023 section 7). The credential version is compared under a lock on the identity row inside the transaction that writes `identity.signed_in`, and the guard is called after the commit, so the window is one function call wide. Closing it means either holding a landlord transaction open across a session write or re-checking after the guard, which is re-authentication — both task T17's~~ Narrowed by Phase 2 task T17, PR A, and recorded as narrowed rather than closed: the session is stamped with the version that comparison read under the lock, so such a sign-in survives exactly one response and the session gate ends it on the next request on any host. The one signed-in response still happens. Closing it to zero still means holding a landlord transaction open across a session write, which decision 0023 section 7 weighed and rejected. | Build | Done, narrowed (decision 0026 section 2) |
| ~~A refused recovery code writes no audit entry, and the recovery screen and the code-creation POST are unthrottled, like every other sign-in surface (Phase 2 task T14, decision 0023 section 2). A code is 24 Base32 characters of which 16 are hashed, so guessing is not the exposure a six-digit code is — but the rate limit, the lockout counter and the failed-attempt record are task T18, and nothing from Phase 2 is released before it~~ Closed by Phase 2 task T18, PR A1: both recovery POSTs are behind the same per-account counter as every other second-factor surface, and the creation POST carries a ceiling of five per ten minutes besides. | Build | Done |
| `identity_recovery_code.used_at` and `identities.credential_version` can each be moved backwards by a hand-written or query-builder UPDATE (Phase 2 task T14): neither table is protected in `StatementPolicy` and there is no narrower MySQL grant until decision 0007's second application account. Un-spending a recovery code or rolling a credential version back would restore a spent credential or revive a stale pending session. Asserted as gaps by `RecoveryCodeUseTest` and `CredentialVersionTest`, in the same spirit as `identity_totp.last_step` and `identity_passkey.sign_count` | Build | Phase 4 |
| Recovery codes are shown in exactly one response and no route shows them again (Phase 2 task T14, decision 0023 section 3). Replacing a set while unused codes remain needs a pass by an authenticator app or a passkey, offered as a control on the second-factor page, so somebody who loses the printout and whose only factor has become unusable needs `ots:reset-identity-factors`. A self-service "show me my remaining codes" or "replace my codes" screen for a signed-in person belongs with the user screens | Build proposes, Max approves | Phase 5, with the user screens (deliverable 7) |
| `OpenTibbStack\Core\Identity\RecoveryCode` holds a second RFC 4648 Base32 encoder (Phase 2 task T14): `Encryption\Totp`'s is private, and the isolation registry's witness asserts that `packages/core/src/Encryption` holds nothing but `Totp.php` (decision 0020 section 2), so it can neither be reached from there nor moved there. Twelve duplicated lines, accepted knowingly, folded together by the phase that publishes an encoding utility | Build | Phase 3 |
| ~~Creating a set of recovery codes spends ten bcrypt hashes, measured at 1.84 s on the development machine at the shipped `BCRYPT_ROUNDS=12` (Phase 2 task T14, decision 0023 section 6). They are hashed before the transaction opens, so none of it is spent holding a row lock, but it is a visible pause on one unthrottled POST and a cheap way to make a server work. The levers are the code count, which is a decision 0023 change, and the rate limit, which is task T18~~ Closed by Phase 2 task T18, PR A1 for the rate-limit half: the ten-hash creation POST carries a ceiling of five per account per ten minutes, counted before the hashing begins. The code count is unchanged and remains a decision 0023 question. | Build proposes, Max approves | Done |
| ~~`GET /sign-in/totp/enrol` now opens a landlord transaction and takes a lock on the identity row, because showing the secret creates the factor row (Phase 2 task T14, decision 0023 section 7). On an endpoint that is unthrottled until task T18 that is also a lever against one account's enrolment: the lock is held for one SELECT and at most one INSERT, and a request that cannot take it answers 503 rather than carrying on~~ Closed by Phase 2 task T18, PR A1: the enrolment GET carries a ceiling of thirty per account per ten minutes, counted before the transaction opens, so a refused request never takes the lock on the identity row. | Build | Done |
| A handoff token row is not protected in OpenTibbStack\Core\Database\StatementPolicy and there is no narrower MySQL grant until decision 0007's second application account, so a hand-written or query-builder UPDATE can set identity_handoff_token.used_at back to null or push expires_at out and so un-spend or revive a token, in exactly the way identity_recovery_code.used_at and identities.credential_version already can; asserted as a gap by HandoffGapsTest | Build | Phase 4 |
| The handoff exchange spends one bcrypt check per attempt, about 150 ms at the shipped BCRYPT_ROUNDS=12, on a route that is unauthenticated and unthrottled until task T18, so posting guessed tokens to a practice host is a cheap way to make a server work; the levers are the rate limit, which is task T18, and swapping the verifier comparison for a SHA-256 digest, which would widen decision 0020 section 2's primitive boundary and needs its own proposal Narrowed by Phase 2 task T18, PR A1: the handoff **issue** leg carries a ceiling of twenty per account per ten minutes, counted before the token transaction, so posting repeatedly to mint tokens is bounded. The **exchange** leg is deliberately left unlimited — it burns the browser handle on its first attempt whatever the answer, and a per-practice ceiling would let one stranger block a whole practice — so its one bcrypt check per attempt with a live handle still stands. Swapping the verifier comparison for a SHA-256 digest is untouched and remains a proposal nobody has filed. | Build proposes, Max approves | Phase 2 task T18, PR A2 |
| The handoff requires every central host to sit under the tenant domain space, because the one cross-host POST in the flow carries the practice host's session cookie under SameSite=Lax and a cross-site POST would not; OpenTibbStack\Core\Tenancy\CentralHosts still accepts a host outside that space for a central surface that never hands off, so the handoff refuses on such a host at the issue leg with the ordinary one-sentence refusal rather than the platform refusing to boot, and the check is a plain suffix test on a dot boundary that also refuses some hosts a browser would call same-site because deciding that correctly needs a public suffix list | Max | Phase 5 |
| ~~A refused handoff exchange writes no audit entry, like every other refused sign-in surface in Phase 2, for the reason task T9's row gives: an unauthenticated POST appending to an append-only table that is never pruned by design is an unbounded growth path. Task T18 owns the failed-attempt record together with the rate limit that makes it bounded~~ Closed by Phase 2 task T18, PR A1, as a decision rather than a record: a refused handoff exchange still writes nothing. Every attempt burns the browser handle, so it is not a guessing surface, and an entry a stranger can cause at will is what an append-only table cannot carry (decision 0027 section 5). | Build | Done |
| ~~Signing out on one host ends one session and nothing else, and Phase 2 task T10 multiplies the problem: cookies are host-only and practice sessions live in per-tenant Redis prefixes, so somebody who has entered three practices and the central host holds four independent sessions. Task T17 now owes ending sessions on hosts other than the one the request arrived on, which means a session index keyed by identity and a decision about what a session row holds~~ Closed by Phase 2 task T17, PR A, with a credential stamp and **no** session index, which Max approved on 2026-12-27: the central `Sign out` raises `identities.credential_version`, every signed-in session of that account carries the number it was opened against, and the gate ends each of them on its next request wherever it is. It also refuses a pending sign-in and an unspent handoff token of that account. There is one sign-out control and no separate "sign out everywhere" route. Decision 0026 section 3 records what a counter cannot do that an index could. | Build | Done |
| A handoff token row is deleted by the next issue for the same identity rather than by a scheduled command, so once a later token has swept it an operator cannot answer "was a token issued and never used" from the database; identity.handoff_issued with no identity.handoff_exchanged after it answers that from the audit log instead, and the Phase 4 audit viewer should list the pair | Build | Phase 4 |
| The browser handle a handoff token is bound to travels in one query string, to one central host, so somebody who can read that host's access log live and inside the token's window holds a usable handle and could bind a token of their own to that browser; the handle expires on the token's clamp, is replaced on every arrival and is forgotten on every exchange, and closing the residual entirely means not passing it through a URL at all, which needs a fifth leg or a cross-origin read (decision 0024 section 3) | Max | First production deployment |
| GET /practice/enter on a practice host answers a 303 redirect where an unknown host answers the neutral not-found page, which confirms that a subdomain resolves to a practice; it is not a new oracle today, because GET / is declared ots.public and already answers on every practice host, and because a refused POST /practice/enter carries the session and XSRF cookies where an unknown host carries none (decision 0024 section 12), so two routes and one header already confirm the same thing; if / is ever taken off the practice hosts, all three need one answer together | Build | Phase 5, with the OTS component set |
| The practice picker shows tenants.name for every membership of the signed-in person (Phase 2 task T11, decision 0025), so once Phase 3 deliverable 11 encrypts that column the page decrypts one name per membership on each view. Phase 3 must keep the page working through the re-wrap, must decide what the picker shows for a practice whose name cannot be decrypted so that one bad row does not lock a person out of every practice, and must keep the sort in PHP | Build | Phase 3 |
| Cache-Control: no-store on a page that carries personal data is set by hand on the practice picker (Phase 2 task T11, decision 0025), and nothing enforces it on the next such page. Phase 5 builds the first screens with personal data on every page and must set the header in one place for all of them rather than page by page | Build | Phase 5, with the OTS component set |
| A device list, "sign out my other session but keep this one", and "where am I signed in?" are not possible with a credential counter and are not built (Phase 2 task T17, decision 0026 section 3). Each needs a landlord row per session, written on every request on every host, with its own retention and its own sweeper, and no Phase 2 deliverable asks for one. Revisit with the first screen that wants a device list. | Build proposes, Max approves | Phase 5, with the user screens |
| An idle or absolute session end is noticed on the next request, so a session nobody returns to lapses at the Redis TTL and leaves no audit entry, and two requests that meet the same expired session write two entries (Phase 2 task T17, decision 0026 section 12). Writing an entry for a session nobody came back to would need a sweeper on every host holding a lock over Redis; deduplicating the pair would need the same lock. Accepted. | Build | Accepted |
| Nothing in Phase 2 polls, so no `ots.quiet` marker is built (Phase 2 task T17, decision 0026 section 9). When the first polling surface arrives the rule is that the **route** says it polls and no header ever decides it: `Request::ajax()`, `prefetch()` and `isPrecognitive()` each read a header a client sets, and a session's life may not depend on a claim the client makes. The residual the day it is built is that an unmarked polling route keeps a session alive on an unattended screen. | Build | Phase 5 |
| A per-practice idle time, which may only ever be shorter than the platform's, is not built (Phase 2 task T17). A practice that wants its screens to lock sooner than the platform's 60 minutes cannot say so, and a practice must never be able to say "longer". It needs a per-tenant setting, a place to edit it and a rule that the shorter of the two wins. | Build proposes, Max approves | Phase 5, with the OTS component set |
| Each host has its own idle clock (Phase 2 task T17, decision 0026 section 7), so an hour of work inside one practice ends the central session and any other practice's session, and the person meets the sentence and signs in again when they come back to it. Accepted by Max on 2026-12-27: each session is reached by its own requests, and a session nobody sends a request to is a session nobody is using. A shared last-seen across hosts would need the session index this task deliberately does not build. | Build | Accepted |
| `identities.credential_version` can still be moved backwards by a hand-written or query-builder `UPDATE`, and from Phase 2 task T17 that also revives a signed-in session on every host rather than only a stale pending one. The gap is unchanged and its consequence is wider. Asserted as a gap by `CredentialVersionTest`. | Build | Phase 4, with decision 0007's second application account |
| Task T18's rate limit must cover two surfaces this task adds or widens: `POST /sign-out`, which anybody holding a session can press repeatedly and which now writes two audit entries and one `UPDATE` each time, and the session gate's own refusals, which are one primary-key read each and need no limiter of their own. It must also bound how many sessions a stranger can start, because each one now stays in Redis for a day. Task T15 (suspension) should raise the same credential version in the transaction that suspends an account, or refuse a suspended row in the gate, which costs no query because the row is already loaded — T15 chooses, and task T17 deliberately leaves no seam for it. Task T16 (impersonation) has to decide whose credential version an impersonated session is stamped with and whether the impersonated person's sign-out ends the admin's impersonating session. Narrowed by Phase 2 task T18, PR A1, and one of its premises is corrected. `POST /sign-out` is given **no** limiter and needs none: `SignInSession::signOut()` returns without writing anything when nothing was pending and nobody was signed in, so a stranger pressing it repeatedly writes no audit entry and performs no `UPDATE`, and a signed-in person's first press ends the session, which makes the second press a stranger's. A limiter there would also break decision 0026 section 11, which requires that somebody who believes a stranger holds their account can press it at once. The session gate's own refusals are given no limiter, as the row says they need none. How many sessions a stranger can start is **not** closed: every page view without a cookie starts one that stays in Redis for a day, and limiting that belongs to the reverse proxy. | Build | Phase 2 tasks T15 and T16; stranger sessions: v1.0 release |
| Re-authenticating inside a practice, and returning through the handoff, is not built (Phase 2 task T17, PR B, decision 0026 section 13). `ots.recent` is reachable only on a central host, because `GET /re-authenticate` declares `ots.central` and `Access\CentralRoute` answers the neutral not-found page on a practice subdomain. A practice route that wanted a recent factor needs a page on that host, a pass vocabulary on that host's own session, a decision about whether a central pass counts there, and a way back through the handoff that carries nothing in a URL. The residual until then is that a sensitive action inside a practice cannot be gated at all. | Build proposes, Max approves | Phase 5 |
| No production route carries `ots.recent` (Phase 2 task T17, PR B). The middleware, the page and the audit action ship with a test-only route proving them, in the shape task T10 PR A shipped `ots.practice`, and `tests/Architecture/MiddlewareOrderTest.php` fails the check command the day a production route gains the alias. Task T16 (impersonation) is the first consumer and has to decide whose pass a gated action inside an impersonation needs, the administrator's or the impersonated person's, and whether starting or ending an impersonation clears `ots.recent_*`; the identity binding fails closed either way, so T16 inherits a refusal rather than a hole. T16 should also give the session a new id when somebody confirms, so that a copied session cookie does not gain the confirmation: today the id stays the same. Until T16 ships, the gate's redirect and its 403 have never answered a browser. | Build | Phase 2 task T16 |
| ~~A refused re-authentication writes no audit entry, and all three re-authentication routes are unthrottled until task T18 (Phase 2 task T17, PR B, decision 0026 section 13). `POST /re-authenticate` is task T12's six-digit guessing surface reached from a session that is already signed in, which makes it more attractive rather than less; `POST /re-authenticate/passkey` is one signature verification per request; `GET /re-authenticate` is one read and one `random_bytes(32)`; the gate's own refusals are a session read and need no limiter. T18's limiter must be keyed on the **account**, resolved on the server — the pending identity at the sign-in second factor and `$request->user()` here — so that one counter covers both surfaces and signing out to reach `POST /sign-in/totp` does not buy a second set of guesses. The lockout counter and the failed-attempt record go on the same key.~~ Closed by Phase 2 task T18, PR A1: all three re-authentication routes sit behind the one per-account counter, which is the same counter the sign-in second factor uses, keyed on the account and resolved on the server. `tests/Feature/Identity/FactorCounterSharingTest.php` proves that signing out to reach `POST /sign-in/totp` meets the ladder re-authentication filled. The lock is PR B. | Build | Done |
| The gate asks for a recent factor and never for a particular one, and a pass is bound to no action (Phase 2 task T17, PR B). An authenticator code therefore satisfies an action a passkey would, so the gate is as strong as the weaker factor an account holds; and within the 300-second window every gated action passes, so script running in the signed-in page, or somebody at an unlocked screen, can ride a prompt the person answered for something else. The two go together: asking for a stronger factor needs the alias to carry an argument, a vocabulary for it in `Access\RouteDeclarations` and a page that can say why the credential somebody holds is not enough, and binding a pass to one action needs a server-side record of what is being approved and a page that states it. Neither is built. | Build proposes, Max approves | Phase 5 |
| When a session ends while a passkey page is open, `public/js/passkey.js` says that the passkey was not accepted, although it was never looked at (Phase 2 tasks T13 and T17). The answer is a 401 or a redirect, and the script treats everything but success as a refusal. The next click reloads the page and leads to the sign-in screen, so it is a wrong sentence and not a dead end. The fix is one more sentence for a session that has ended, on the sign-in and the confirmation page alike | Build | Phase 5, with the OTS component set |
| A refused attempt names no address, so a dictionary attack across addresses that hold no account leaves no audit trail at all (Phase 2 task T18, decision 0027 section 10). That is what bounds the append-only table, and it is the reason the Phase 4 security dashboard cannot answer "which addresses were probed". Answering it needs a second, prunable store, which the retention decision deferred by decision 0007 has to settle first | Build | Phase 4 |
| The Redis the login counters use must not evict. The wait ladders live on the `default` connection (Phase 2 task T18), and a Redis that evicts those keys hands every attacker one free allowance back. OTS cannot assert a server's `maxmemory-policy` without changing Redis configuration, so the requirement is documented in `skeleton/README.md` and carried here: run that connection with `noeviction`, or give the counters a Redis database of their own | Max | v1.0 release |
| `OTS_PSEUDONYM_KEY` must be the same on every application server (Phase 2 task T18, proposal 0007). Two servers with two keys give one address two wait ladders, which halves every sign-in limit without failing anywhere. Nothing in OTS can detect the disagreement: each server's answer is internally consistent. A deployment check that compares the key across servers is an operator control | Max | v1.0 release |
| Somebody who knows only an address can keep a brand-new browser out of that account by making one refused attempt every fifteen minutes (Phase 2 task T18, decision 0027 section 8). A browser that has completed a sign-in for the account keeps its own allowance, so anybody who has signed in on that machine is unaffected; anybody who has not waits. Closing it entirely means either no shared ladder, which restores full-speed password guessing, or a challenge no deliverable asks for | Build proposes, Max approves | Phase 4 |
| Per-IP limiting is not built (Phase 2 task T18, PR A2). `skeleton/bootstrap/app.php` calls `trustHosts()` and never `trustProxies()`, so `request()->ip()` is `REMOTE_ADDR` and behind a reverse proxy every request on the platform shares one address: a per-IP limiter on that deployment would refuse everybody at once the first time it fired. A masked IP address in a cache key is also arguably personal data, given that `landlord_audit.ip` is encrypted under decision 0016, so the layer may need to key through the same pseudonym. Both questions are A2's | Build proposes, Max approves | Phase 2 sign-off |
| ~~An exception reported from inside the central sign-in path writes the typed email address, and the first fifteen characters of the password, into the application log: PHP builds a stack trace with the arguments of every frame unless `zend.exception_ignore_args` is on, and that setting is on in the shipped production `php.ini` and in nothing else~~ Closed by Phase 2 task T18, PR A1: every parameter that carries a password, a code, a token, a secret or an address carries `#[SensitiveParameter]`, on the published contracts as well as the implementations, which replaces the argument with `Object(SensitiveParameterValue)` in every trace whatever the setting says. `tests/Architecture/SensitiveParameterTest.php` walks both source trees by reflection and fails the check command on a missing one, with two probes and an exception list that is empty; `tests/Feature/Identity/SignInTraceTest.php` turns the setting off, fails the audit write during a sign-in with a correct password, and reads the log. The paths task T9 and task T14 built are covered by the same attributes, because the leak was always in the arguments rather than in the reporting | Build | Done |

## Sign-off record

| Phase | Signed off by | Date | Notes |
| --- | --- | --- | --- |
| 0 | Max | 2026-12-02 | Full check passes (Pint, PHPStan max, Deptrac, Pest 102/102). CI proven to fail on a landlord/tenant mix (PR #1). Merge blocking enabled when the repo went public. Carry-over to Phase 1: landlord and tenant migration folders. |
| 1 | Max (decision delegated to Overwatch) | 2026-12-11 | Full check passes (1625 tests, 6292 assertions, Deptrac 0 violations), CI green on T12, T12a and T12b. Independent security review by a separate session: 12 findings; F1, F2, F3, F5 and F9 fixed in T12b, the rest recorded as open items. Accepted gaps recorded in the Open items table: files isolation, worker restart, model-call write, connect timeout. |
| 2 | | | |
| 3 | | | |
| 4 | | | |
| 5 | | | |
| 6 | | | |
| 7 | | | |
| 8 | | | |
| 9 | | | |
| 10 | | | |