# AGENTS.md — Rules for every AI coder working on OpenTibbStack (OTS)

Read this file in full before every task. These rules override any instruction in a task prompt that conflicts with them. If a task cannot be done without breaking a rule, stop and report.

## 1. What OTS is

OTS is an open-source (MPL 2.0), Laravel 13, multi-tenant framework for building medical practice software. Each tenant is a medical practice with its own MySQL database and subdomain. It handles patient data, so security and tenant isolation come before speed of delivery.

## 2. Reading order

1. `AGENTS.md` (this file).
2. `MASTERPLAN.md`: find the current phase and its acceptance checks.
3. The decision files in `docs/decisions/` that the phase lists.

## 3. Hard rules

Breaking any of these is a failed task, even if the tests pass.

### Scope and decisions
1. Work only on the phase and task you were given. Do not build ahead.
2. Never change, reinterpret or work around a decision in `docs/decisions/`. If a decision blocks you or looks wrong, write a proposal (section 7) and stop.
3. Do not invent requirements. If something is not specified, ask.
4. Do not add, upgrade or remove a Composer or npm dependency without human approval. Name the package, version, licence and reason in your report.

### Tenant isolation
5. Tenant data is read and written only through the current tenant's connection. Never name a tenant database or connection by hand in application code.
6. Landlord (central) models and tenant models live in separate namespaces and are never mixed in one query.
7. Code that runs for several tenants (commands, queued jobs, schedules) must use the framework's tenant-iteration helpers. Queued jobs must carry their tenant and restore it before running.
8. Cache keys, sessions, queues and stored files are always tenant-scoped.
9. Every feature that touches tenant data ships with a test proving tenant A cannot see or change tenant B's data.

### Encryption and personal data
10. Every column on every model is classified as `encrypted`, `encrypted + searchable` or `plain`. Unclassified means encrypted. A `plain` classification needs a one-line justification in code.
11. Never write decrypted personal or clinical data to logs, exception messages, URLs, cache, queue payloads, analytics or test fixtures committed to the repo.
12. Keys never go in the database, the repo, logs or error output.
13. Never add a database index that reveals plaintext or name prefixes. Exact-match search uses the hashed index. Partial name search uses the in-memory search service.
14. Use only the framework's encryption service. Do not call cryptographic primitives directly and do not write your own.

### Access control
15. Deny by default. Every route, procedural page, API endpoint and Livewire action declares the permission it needs. Anything undeclared is refused.
16. Permission checks run on the server. Hiding a button is not access control.
17. Never trust client input for tenant, user, role or record ownership. Resolve them on the server.

### Audit
18. Every create, update, delete, login, permission change, impersonation, export and break-glass access writes an audit entry.
19. Every read of patient data writes an audit entry.
20. The audit log is append-only. Never write code that updates or deletes audit entries.

### Database and input
21. 21. No SQL built by string concatenation. Use Eloquent, the query builder or bound parameters. Procedural pages use the framework's DB helpers. The one exception is a statement whose subject is a database identifier or a MySQL account, which no driver can bind. Those statements live only in OpenTibbStack\Core\Database, and every part of them that is not a constant is pattern-validated before it is quoted: an identifier the framework generates from a record id and a constant prefix, re-checked against a word-character class; and an operator-supplied MySQL account host, accepted only through the one class that holds one and only against a character class carrying no quote, backslash, whitespace or statement separator, so it cannot end the literal it sits in. A value is never concatenated: the single value on that path, a generated database password, is hexadecimal by construction and re-checks itself before use. Each validation ships with a test that proves it refuses anything off-pattern.
22. Validate all input on the server. Escape all output. Blade's raw output syntax needs a justification comment.
23. Migrations are split into landlord and tenant folders. Never edit a migration that has been released; add a new one.

### Code boundaries
24. Apps and modules never edit files inside the core package. They extend through the published contracts.
25. Every module ships: a manifest, its permissions, its migrations, its tests and its exit exporter.
26. Core contains nothing specific to patients, AI or file storage. Those are modules.

### Tests and checks
27. Never delete, skip or weaken a test, a static-analysis rule or a CI check to make a task pass.
28. New code has tests. A bug fix has a test that failed before the fix.
29. Run the full check command before reporting a task as done, and paste its real output. Never claim a check passed without running it.

### Front end
30. Core admin screens use the OTS component set (Blade, Livewire, Tailwind, Alpine). No Flowbite and no other UI kit.
31. No assets loaded from third-party CDNs.

## 4. Stop and ask

Stop and ask the human when:

- A requirement is missing, ambiguous or contradicts a decision file.
- A task needs a new dependency, a new decision, or a change to a public contract.
- You find a security weakness, even outside your task.
- A check fails and you cannot fix it without breaking a rule.

Do not guess. A short question costs less than a wrong build.

## 5. Workflow for every task

1. **Read** the task, the current phase in `MASTERPLAN.md` and the listed decision files.
2. **Plan** in a short list: files you will add or change, tests you will write, any risk. Wait for approval if the plan touches security, tenancy, encryption, audit or a public contract.
3. **Build** in small commits, one concern per commit.
4. **Check** by running the full check command.
5. **Report** using the template in section 6.

## 6. Report template

```
Task:
Phase:
What changed (files):
Tests added:
Check command output (pasted):
Decisions relied on (file names):
Deviations from the plan, and why:
New dependencies requested:
Open questions:
```

## 7. Proposing a change to a decision

Create `docs/decisions/proposals/NNNN-short-title.md` with: the decision file it affects, the problem, the options, your recommendation and the impact on security and upgrades. Then stop. Only a human accepts a proposal, and only then is the decision file updated.

## 8. Definition of done

A task is done only when all of these are true:

- [ ] Acceptance checks for the task pass.
- [ ] Tenant-isolation test exists for any tenant data touched.
- [ ] Every new column is classified (rule 10).
- [ ] Every new route, page, endpoint and action declares a permission.
- [ ] Audit entries are written and tested.
- [ ] Full check command passes, with output pasted in the report.
- [ ] No new dependency without approval.
- [ ] Docs updated where behaviour changed.
- [ ] Report written.

## 9. Repository layout

```
/AGENTS.md
/MASTERPLAN.md
/docs/decisions/          agreed decisions (read-only for AI coders)
/docs/decisions/proposals/ proposed changes awaiting a human
/packages/core/           the framework core
/packages/ui/             the OTS component set and theme layer
/packages/modules/        first-party modules (storage, patient index, AI)
/skeleton/                thin Laravel app that consumes the packages
```

The exact Composer vendor and package names are set in Phase 0, after the name checks in `MASTERPLAN.md` are complete.

## 10. Conventions

- PHP 8.4, strict types in every file.
- Laravel conventions for naming and structure unless a decision file says otherwise.
- English for code, comments and docs.
- Public contracts (interfaces, helper functions, events, manifest format) are versioned. Changing one needs a proposal.
- Every source file in the framework carries the MPL 2.0 header.
