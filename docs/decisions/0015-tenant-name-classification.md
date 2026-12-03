# 0015 — Classification of the tenant name column

Status: Agreed
Date: 2026-12-03
Affects: 0005

Accepts proposal 0001 (`docs/decisions/proposals/accepted/0001-tenant-name-classification.md`), Option B. Raised by Phase 1 task T3, which shipped the landlord `tenants` table. Max accepted it after T3 merged; this file is what T3's migration docblock points at from now on.

## Decision

The `name` column of the landlord `tenants` table holds the practice's name, and a solo practice is very often named after its practitioner. The schema cannot tell an organisation's name from a person's name, so the secure-by-default rule in decision 0005 applies:

- **`tenants.name` is classified `encrypted`, not searchable.** It is tier B data in decision 0005 terms, treated as tier A: encrypted with no hashed index, because nothing searches a tenant by name.
- **It stays plain until Phase 3.** The platform key does not exist before Phase 3 deliverable 1, and building a local encrypter early would break `AGENTS.md` rule 14. Plain is the shipped state, not the agreed end state.
- **Phase 3 encrypts it under the platform key, by a new migration.** It joins `tenants.db_password` in the data migration that re-wraps the interim `APP_KEY` columns, and gets the same versioned-key treatment as every other encrypted column. No released migration is edited (`AGENTS.md` rule 23).
- **Tier C does not gain a kind of field.** The closed list in decision 0005 is unchanged, and this file is not a precedent for classifying any other name as plain.
- **No hashed index on `tenants.name`, now or later.** Adding one needs its own proposal, under decision 0006.

Three columns on the same table are unaffected and stay plain: `subdomain` (in every URL already, and resolved from the Host header before any key exists), `database` and `db_username` (MySQL identifiers, infrastructure metadata).

## Why

A practice name is on none of the field kinds tier C lists — record IDs, links between tables, service dates, amounts, status flags — so leaving it plain means widening a closed list for a column that holds a person's name for an unknown share of tenants. Decision 0005 exists for exactly that case: a field is encrypted unless a developer marks it plain.

The alternative, keeping it plain permanently, asks every future reader to know that this one name column is sometimes personal data and to remember not to log it. Encrypting it makes the tenant name the same as every other name in the system, which is the version a reader gets right by default.

The cost is small and already paid elsewhere. Tenants number in the hundreds, not the hundred thousands, so a platform-admin list that sorts and filters names in memory is not a performance problem, and `tenant_artisan_search_fields` in `config/multitenancy.php` already matches on `id` and `subdomain` only, so the command line loses nothing.

## Rules for coders

- Treat `tenants.name` as encrypted data from now on, whatever the column currently holds: never log it, never put it in an exception message, a URL, a cache key, a queue payload, an analytics event or a committed test fixture (`AGENTS.md` rule 11).
- Identify a tenant by `id` or `subdomain` in every message a human or a log file might read. Anything that runs before the encryption service is available — early boot, a connection failure path, the tenant finder — uses those two and never the name.
- Do not add an index, a hashed index or an `ORDER BY` on `tenants.name`. Sort and filter tenant names in memory.
- Do not encrypt the column before Phase 3 deliverable 1, and do not write a local encrypter for it (rule 14).
- Phase 3: the re-wrap migration covers `tenants.db_password` and `tenants.name` together, and the dump-scan acceptance check covers both.
- `Tenant::$name` keeps its `string` type. Adding the cast does not change the returned type, so it is not a published-model change under decision 0014 section 1 and needs no further proposal.

## Consequences

- Between now and Phase 3, one organisation name per practice sits in clear in the landlord database, and a landlord dump lists every practice on the platform by name. Decision 0005 layers 1 and 2 — the DB server reachable only from the app server, encrypted disk and backups — are what carry that gap.
- After Phase 3, `tenants.name` cannot be sorted, range-queried or pattern-matched in SQL. Platform-admin screens (Phase 5 deliverable 5) do both in memory.
- Phase 3 gains one column in an already-planned data migration and one column in an already-planned acceptance check. Nothing else in the plan moves.
- Losing the platform key makes tenant names unreadable along with the rest of the central encrypted data. The key backup drill in Phase 3 deliverable 9 already covers it.

## History

- 2026-12-02 — Phase 1 task T3 shipped `tenants.name` as plain, with the classification written up as proposal 0001 rather than decided in code.
- 2026-12-03 — Max accepted Option B. Recorded here.
