# 0001 — Classification of the tenant name column

Status: Accepted — Option B, 2026-12-03. Recorded as decision 0015.
Date: 2026-12-02
Affects: 0005
Raised by: Phase 1 task T3 (landlord `tenants` table)

## The problem

The landlord `tenants` table has a `name` column holding the practice's name. Rule 10 needs every column classified, and decision 0005 says a field is encrypted unless it is marked plain, with tier C — the plain tier — a closed list: "record IDs, links between tables, service dates, amounts, status flags".

A practice name is on none of those. It was shipped in T3 as `plain`, which is why this proposal exists: either tier C gains a kind of field, or the column changes.

Two things make the call less obvious than it looks:

- A practice is an organisation, and an organisation's name is not personal data in the way a patient's name is. It appears in the platform admin's tenant list, in `tenants:artisan` output and in operational logs, none of which are patient-facing.
- A solo practice is very often named after its practitioner. "Dr A B Patel" as a tenant name is a person's name, and decision 0005 puts names in tier B, "encrypted, with a hashed index for exact-match search". The same column therefore holds organisation data for one tenant and personal data for the next, and nothing in the schema can tell them apart.

## Options

### A. Keep `name` plain, with the justification in the migration (what T3 shipped)

Tier C gains one kind of field: the identity of a tenant as an organisation, in the landlord database only.

- The platform admin can list and search tenants with no key available, which matters because the landlord side is read before any tenant exists. The tenant finder, the state commands and `tenants:artisan` all run there.
- Nothing is hidden: the exposure is one organisation name per practice in the central database, and the practice's own patient data is unaffected.
- The cost is that a solo practitioner's personal name sits in clear in the landlord database, and a landlord dump lists every practice on the platform by name. The second part is true of `subdomain` regardless, since the subdomain is in every URL.

### B. Encrypt `name` under the platform key in Phase 3, by a new migration

Decision 0005 already provides a platform key for central data, and Phase 3 deliverable 1 builds it. A Phase 3 data migration re-encrypts the column, the same way the `db_password` column is re-wrapped off APP_KEY.

- No personal name sits in clear in the landlord database, whatever a practice calls itself.
- `name` can no longer be sorted or pattern-matched in SQL, so the platform admin's tenant list sorts and filters in memory. With tenants numbering in the hundreds, not the hundred thousands, that is not a performance problem.
- Exact-match search on a tenant name needs a hashed index (tier B treatment) or no search at all. Searching tenants by `subdomain` and `id` is what `tenant_artisan_search_fields` already does, so the command line loses nothing.
- Anything that reads a tenant name before the encryption service is available — early boot, a failure path that reports which tenant failed — has to use the id or the subdomain instead. That is already the rule for exception messages (rule 11), so it is a constraint, not a new cost.

### C. Treat the tenant name as tier B now

Rejected as an option for this phase. The hashed index and the encryption service are Phase 3 deliverables 2 and 5; building either early is building ahead, and building a local version of either breaks rule 14.

## Recommendation

**Option B**, with the column staying plain until Phase 3 as shipped.

The deciding point is that the schema cannot distinguish a practice name from a practitioner's name, and the secure-by-default rule in decision 0005 exists for exactly that case. Option A asks a future reader to know that this particular name column is sometimes personal data and to remember not to log it; option B makes it the same as every other name in the system.

Nothing in Option B needs to happen now. The work is one Phase 3 data migration next to the `db_password` re-wrap, which is already planned.

## Impact on security and upgrades

- **Security:** Option B removes one source of personal data from the central database and from any landlord backup. Option A leaves it, mitigated only by the hardening in decision 0005 layers 1 and 2.
- **Upgrades:** either way, no public contract changes. `Tenant::$name` keeps its type; under Option B it gains a cast, which decision 0014 section 1 counts as a published-model change only if the returned type changes. It does not — a cast from and to `string`.
- **Phase 3:** Option B adds one migration and one line to the Phase 3 re-wrap, and the Phase 3 acceptance check that scans a raw dump for seeded plaintext then covers the tenant name as well.

## Decision

Accepted 2026-12-03, Option B: `tenants.name` stays plain through Phase 1 and is encrypted under the platform key in Phase 3 by a new migration. Recorded as decision [0015](../0015-tenant-name-classification.md), which is the file coders read. This proposal is kept for the options and the reasoning behind the choice.
