# 0004 — Roles and permissions: no package, built in core

Status: Accepted, 2026-12-14. Recorded as decision 0018.
Date: 2026-12-11
Affects: 0004
Raised by: Phase 2 task T0, discharging decision 0004's consequence line

## Context

Decision 0004's last consequence line reads: "The package used for roles and permissions is chosen in Phase 2 by proposal." This is that proposal, and the answer it recommends is that there is no package. Roles, the permission registry, the gate, copy-from-base and (in Phase 4) field-level deny are built in core.

That is a proposal and not a unilateral call, because the line commits Phase 2 to making the choice by proposal, and "none" is a choice the line has to be allowed to produce. It would be a worse outcome to adopt a package because the sentence implies one exists.

The candidate everyone reaches for first is `spatie/laravel-permission`, which is the de-facto Laravel answer: a `roles` table, a `permissions` table, two pivots, a `HasRoles` trait, a cached permission map and a Gate integration. The question is not whether it is good — it is, and it is maintained by the same house as `spatie/laravel-multitenancy`, which decision 0003's implementation already uses. The question is how much of what Phase 2, 4 and 6 need it actually supplies, and what the remainder costs in adapters and overrides.

## The decision proposed

**No package for roles and permissions. Core builds it.**

Specifically, built in core and owned by OTS:

- **Roles**, per tenant, in the tenant database (Phase 2 deliverable 6), with the three built-in roles `Doctor`, `Staff` and `Tenant Admin` (deliverable 7) undeletable.
- **The permission registry** in code (deliverable 9), with core registering its own permissions and modules registering theirs from Phase 6.
- **The gate**: one authorisation path that every route, controller, Livewire action (Phase 5) and procedural page (Phase 5) declares against, deny by default (deliverable 10).
- **Copy-from-base** for custom roles (deliverable 8).
- **Field-level deny** when Phase 4 deliverable 8 arrives, in the same model rather than beside it.

No `spatie/laravel-permission`, no alternative permission package, and therefore no new Composer dependency from this proposal. Laravel's own `Illuminate\Auth\Access\Gate` is framework, not a new dependency, and core wires its registry into it rather than replacing it.

## Why — read from what the code has to do

Each of these is a requirement already written down somewhere in the repository, not a preference.

**1. The registry must be in code (Phase 2 deliverable 9).** Deliverable 9 says "core and (later) modules register their permissions in code". A package of this kind stores permissions as rows: a permission exists because someone inserted it, and it exists per tenant database. That inverts the direction Phase 2 asks for. With a code registry, the set of permissions is a property of the installed code, identical in every tenant, reviewable in a diff and checkable by CI — which is what deliverable 10's acceptance check ("CI fails if such a route exists") needs, because a route's declared permission has to be resolvable at analysis time, with no database and no tenant. A row-based registry cannot answer that question in CI at all.

**2. Copy semantics (Phase 2 deliverable 8).** A custom role is created by copying a base role and adjusting it, and decision 0004's rules for coders state the invariant: "Built-in roles cannot be deleted. Changing a copy never changes the base role." Copy-and-detach is a specific semantic — a point-in-time snapshot of the base role's permission set, with no link back — and it is not what a package's role model gives by default. Building it as an override of someone else's role model means the override has to hold against their future releases; building it in core means the invariant and its test sit in the same package.

**3. An audit entry on every permission change (rule 18).** Rule 18 names "permission change" explicitly, and rule 20 makes the audit log append-only. Every write path that touches a role, a role's permissions or a user's role assignment has to write an audit entry through `OpenTibbStack\Core\Contracts\WritesAudit`, which decision 0016's rules for coders make the only legitimate route — "Do not build an `AuditEntry` by hand: the actor, the time and the key reference are resolved by the framework". A package writes its pivot rows through its own models and its own `syncRoles`/`givePermissionTo` calls. Getting an audited entry out of every one of those means hooking model events on classes core does not own, and proving the coverage means proving that no code path in a third-party package writes a pivot row without the hook. Core-owned write paths make that a closed set that a test can enumerate.

**4. Field-level deny (Phase 4 deliverable 8).** "a role can be denied specific fields", with the Phase 4 acceptance check that a denied field is unreadable "through the UI, a procedural page or a model call". That is a deny rule evaluated at attribute-read time, interacting with the Phase 3 encrypted-attribute casts on the same attribute. It is not a permission check with a longer string in it, and no permission package offers it. It will be built in core whatever is decided here. The question this proposal actually answers is whether it is built *inside* the same role model and the same cached resolution, or bolted onto a package's model from outside — and the second is where a deny rule gets to be bypassable, because there would then be two places that answer "may this role see this".

**5. Module-registered permissions (Phase 6).** Phase 6 deliverable 1 makes permissions part of the module contract, deliverable 2 adds per-tenant enable and disable, and the acceptance check is that "A module disabled for a tenant exposes no routes, pages, permissions or API endpoints there". A permission therefore has an owner and a lifecycle: it appears when a module is installed, it is inert for a tenant where that module is disabled, and it disappears when the module is removed — while any role that referenced it keeps working. A code registry models that as what it is: the registry asks the enabled modules what they offer, per tenant, at resolution time. Row-stored permissions turn each of those three events into a data migration across every tenant database, and a disabled module's permissions into rows that are present but must be ignored.

**6. Per-tenant cache keys (rule 8).** "Cache keys, sessions, queues and stored files are always tenant-scoped." A permission map is the thing in this subsystem that most wants to be cached, and a cross-tenant cache key here is not a stale-data bug, it is a tenant-isolation failure: tenant B's role resolution answered from tenant A's map. Phase 1 already built the tenant-scoped cache prefixing, and a core resolver uses it by construction. A package's cache key is the package's business, configurable at best, and every upgrade is a re-verification that the key is still tenant-scoped — against rule 9, which wants a test proving A cannot see B's data for every feature touching tenant data. That test is far easier to keep honest over code core owns.

**7. Decision 0014's model placement.** Tenant models live in `OpenTibbStack\Core\Models\Tenant\*` and landlord models in `…\Models\Landlord\*`; rule 6 and the `ots.landlordTenantMix` PHPStan rule forbid one class referencing both, with `OpenTibbStack\Core\Tenancy\*` the only exemption and "the exemption is not widened without a proposal" (decision 0014 section 3). A permission package's models sit in its own namespace, in neither layer, and its `HasRoles` trait is designed to be used on the application's `User` — which here is a *landlord* identity (decision 0004: the landlord database holds logins and memberships) while the roles are *tenant* rows (deliverable 6). That trait on that model is the landlord/tenant mix the rule exists to prevent, and making it legal means an exemption for a vendor namespace. Core-owned models land in the right layer with no exemption, and the Deptrac layer map needs no new entry.

## Consequences

**What this costs, concretely.** Roughly two tenant tables and the gate wiring:

- A `roles` table in each tenant database, holding the role's name, whether it is built-in, and its permission set.
- A pivot linking a landlord identity id to a tenant role — the per-tenant half of decision 0004's "One user can belong to many tenants, with access set per tenant". The identity id is a record id and plain under decision 0005 tier C; no landlord model is referenced from a tenant model, so rule 6 holds.
- A code registry: core's permissions declared in core, a contract for modules to add theirs in Phase 6.
- A resolver, tenant-scoped and cached, that turns an identity plus a tenant into an allow set.
- Gate wiring, plus the route and controller middleware that makes an undeclared permission a refusal and a CI failure.

Whether the permission set lives in a column on the role or in a third table is a build-time call for tasks T3 (permission registry) and T4 (tenant roles schema), not a decision. Two tables is the shape; the exact normalisation is not what Max is being asked to approve.

**What it buys.** Every requirement above is met by code in the repository, with its own tests, in the layer decision 0014 assigns it, and no adapter layer in between. A new phase that needs a different behaviour changes core rather than fighting a vendor model.

**What it gives up.** A maintained, widely audited implementation of the simple case, and a body of community knowledge for the parts that are genuinely fiddly — cache invalidation on role change, the N+1 on resolving a user's permissions. Core has to get those right itself, and a bug in core's resolver is a bug nobody else is fixing. This is the real cost of the proposal and it should not be written as if it were small.

**What it does not change.** No existing decision is reinterpreted. Decision 0004's consequence line is discharged by being answered, which is what it asks for. No dependency is added or removed. No published contract changes, because none of this surface exists yet.

**Phase 6 note.** When a module registers permissions, the registry contract becomes published surface under decision 0014 section 2 and is versioned from then on (`AGENTS.md` section 10). That is true under either option; under a package it would be a wrapper over a vendor shape, which is the worse contract to be stuck with for the life of v1.

## Alternatives considered

### A. `spatie/laravel-permission`

The strongest candidate: maintained, same house as the multitenancy package already in use, teams and multi-guard support, Gate integration out of the box.

Every statement in this proposal about that package's behaviour — its tables, its `HasRoles` trait, its row-stored permissions, its cache key and its write paths — comes from general knowledge and not from reading its current version, because no network access was allowed for this task. If Max rejects "no package" and names it, each of those statements must be re-checked against the installed version before the evaluation is relied on.

Rejected on the seven points above, and specifically on three of them. It stores permissions as rows where deliverable 9 wants code. Its `HasRoles` trait belongs on the identity model, which is landlord, while the roles are tenant rows — the mix rule 6 and `ots.landlordTenantMix` forbid. And its write paths are its own, so rule 18's audit entry on every permission change has to be enforced from outside the code that does the writing.

The honest summary is that it would supply the role and pivot tables — the part this proposal costs the least to build — and would need overriding or working around for the registry, the audit, the copy semantics, the module lifecycle, the cache scoping and the model placement. A dependency that carries the cheap half and must be fought for the expensive half is a poor trade, and under rule 24 an app or module can never patch core's integration with it, so every rough edge becomes core's problem anyway.

### B. A package plus a core adapter layer

Keep the package for storage and put an OTS contract in front of it, so core's surface is OTS-shaped and the vendor shape stays internal.

Rejected. It pays for both: the dependency and the code. The adapter has to be as complete as the thing it is wrapping for every requirement above, and it adds a layer where a tenant-isolation bug can hide — the adapter being right and the vendor cache key being wrong is exactly the failure rule 8 is written against. It would also need a Deptrac layer for the vendor namespace and an answer for the `HasRoles` trait, which is where option A already failed.

### C. Defer the choice to Phase 4

Field-level deny (Phase 4 deliverable 8) is the requirement that most constrains the design, so decide once it is in hand.

Rejected. Phase 2 deliverables 6 to 10 and 15 build the whole subsystem now, and deliverable 15 seeds the built-in roles into every new tenant from the tenant-creation path. Deferring means Phase 2 builds it anyway and Phase 4 migrates it, across every tenant database. Decision 0004's line says Phase 2 for the right reason.

### D. Laravel's Gate and policies alone, with no role storage

Rejected as not an option: it answers nothing about where a tenant's roles live, and decision 0004 already fixes that they live in the tenant database. Core's gate wiring uses Laravel's Gate, so the useful half of this is in the recommendation already.

## Impact on security and upgrades

- **Security:** the access-control subsystem is the one place where "deny by default" has to be true on every path (rules 15 to 17), and this keeps every path in code core owns and tests. The two concrete isolation risks — a cross-tenant permission cache key, and a second place that answers whether a role may see a field — are both risks that a vendor model inside the subsystem makes harder to close. Against that, core carries the whole correctness burden for the resolver, with no upstream review, so the Phase 2 tests here matter more than usual: rule 9's A-cannot-see-B test for roles, permissions and the cache, and a test that a route with no declared permission is refused and fails CI.
- **Upgrades:** no dependency to track for security advisories, no major-version migration, and no risk of an upstream change to role or cache semantics. The permission registry contract becomes versioned published surface in Phase 6 (decision 0014 section 2), and it will be an OTS shape rather than a vendor shape — which is the difference between versioning something core can evolve and versioning something core only wraps.
- **Dependencies:** none added, none removed. Nothing to name under rule 4.

## What this needs from Max

1. **Accept or reject "no package."** Accepting discharges decision 0004's consequence line; rejecting means naming the package to evaluate, and this proposal is then rewritten against it.
2. **Confirm the cost is acceptable** — roughly two tenant tables, a code registry, a tenant-scoped resolver and the gate wiring, built and tested in core, with core carrying the correctness burden for the resolver and its cache.
3. **Say how decision 0004 records the answer.** Its consequence line currently points at a Phase 2 proposal; once decided it should point at the outcome. Editing decision 0004 is Max's to do, and the shape used before was a new numbered decision file accepting the proposal (decision 0015 for proposal 0001), which also gives Phase 2 tasks T3 (permission registry) and T4 (tenant roles schema) one file to cite.
4. **Confirm the Phase 4 boundary.** This proposal states that field-level deny is built inside the same role model and the same cached resolution in Phase 4, not beside it. If Max wants that re-opened in Phase 4, say so now, because the Phase 2 model shape is where the room for it is either left or lost.

## Decision

Recorded as decision 0018.
