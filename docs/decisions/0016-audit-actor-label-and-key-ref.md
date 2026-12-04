# 0016 — Audit actor labels, and which key wrote an audit row

Status: Draft for Max
Date: 2026-12-04
Affects: 0005, 0007

Raised by Phase 1 task T-A2, which ships the landlord audit table. Two questions had to be answered before the first entry could be written, and they turn out to be one question: an audit row holds personal data, and an audit row can never be rewritten.

## Decision

### 1. `landlord_audit.actor_label` is encrypted from day one

- **Classification: `encrypted`, not searchable.** Tier B data in decision 0005 terms, treated as tier A: encrypted with no hashed index, because nothing searches an audit entry by actor label.
- **Encrypted now, not in Phase 3.** Unlike `tenants.name` (decision 0015), there is no plain interim. The column goes in encrypted, under the application encrypter, and the first row ever written is already protected.
- **The searchable handle is `actor_id`**, which is a record id and plain. Every query that needs to name an actor — "everything this account did" — uses it.
- **`actor_label` is NOT NULL.** Where the system cannot name an actor it stores `unknown`. An entry with an empty actor answers none of the questions the audit log exists to answer.
- **No index on `actor_label`, now or later.** Adding one needs its own proposal under decision 0006, and an index on it would fall under `AGENTS.md` rule 13.

The same classification applies to `reason`, `context` and `ip` on the same table, and to the actor label of the per-tenant audit table in Phase 4.

### 2. Encrypted audit columns are never re-wrapped; `key_ref` says which key wrote a row

- **`landlord_audit.key_ref` is a plain, nullable, 32-character column** holding the *name* of the key that wrote that row's encrypted columns. Never key material (`AGENTS.md` rule 12), so a landlord dump gains nothing from it.
- **Null means the application encrypter's key**, which until Phase 3 deliverable 1 is `APP_KEY`.
- **Phase 3 writes new rows under the platform key** and records its reference, and keeps `APP_KEY` configured as a read key so that rows written before it stay readable.
- **No audit row is ever re-encrypted.** Re-wrapping a stored row means `UPDATE`, and `UPDATE` on a protected table is refused under every bypass purpose (`StatementPolicy`, task T-A1). The Phase 3 data migration that re-wraps `tenants.db_password` and `tenants.name` therefore does not touch the audit tables, and there is no migration that could.
- **A key reference the running code cannot resolve fails closed.** The cast refuses the row and names the row id and the reference only. There is explicitly no fallback to the application key.

## Why

### Why Option C, and not the interim-plain shape used for the tenant name

Three options were on the table for `actor_label`:

- **A — plain forever.** Rejected. An operating-system account is `firstname.lastname` often enough, and a Phase 2 account label is a person's name outright, so this widens tier C's closed list for a column that holds personal data for an unknown share of rows.
- **B — plain until Phase 3, then encrypted and re-wrapped,** mirroring decision 0015 for `tenants.name`. Rejected, and this is the interesting part: it cannot be done. Re-wrapping means rewriting a stored row, the audit table refuses `UPDATE` structurally, and so a column that ships plain here ships plain *permanently*. Decision 0015's shape depends on the `tenants` table being rewritable. The audit table is not.
- **C — encrypted from day one, with `key_ref` recording which key.** Accepted. Nothing about the key hierarchy has to exist first: the application encrypter is already the thing `tenants.db_password` uses in the interim (decision 0015, `AGENTS.md` rule 14 untouched, since the cast goes through the framework encrypter and calls no primitive). What Phase 3 changes is which key *new* rows use, which is one constant in `AuditLog`.

The cost of Option C is that the table holds rows under more than one key reference at once, and a key that is retired has to stay readable for as long as rows written under it are kept. That is a fact about append-only encrypted data, not a cost Option B avoided — Option B merely postponed it and left plain names in the log in the meantime.

### Why the key reference lives on the row

The alternative is a single "current key" setting and an assumption that every row matches it. That assumption is false the moment a key is rotated, and decision 0005 requires versioned keys precisely so rotation is possible. A row that names its own key is readable without knowing the history of the installation.

## Rules for coders

- Treat `actor_label`, `reason`, `context` and `ip` on any audit table as encrypted data: never log them, never put them in an exception message, a URL, a cache key, a queue payload or a committed test fixture (`AGENTS.md` rule 11).
- Identify an actor by `actor_id` in anything a human or a log file reads. Where there is no id — a `cli` or `system` actor — say so by type and say nothing more.
- Write audit entries through `OpenTibbStack\Core\Contracts\WritesAudit`. Do not build an `AuditEntry` by hand: the actor, the time and the key reference are resolved by the framework, and a caller that sets them can get them wrong.
- Set `key_ref` before any encrypted attribute when filling an entry. The casts read it out of the attributes they are handed, and `forceFill()` assigns in order.
- Never write a re-wrap migration for an audit column. If encrypted audit data must be re-keyed, that is a new decision, and the only mechanism available is writing new rows.
- Do not add a `key_ref` fallback. A row written under a key this installation cannot reach is a row that fails closed.
- Phase 3: add the platform key's reference to `AuditLog`, and configure `APP_KEY` as a read key. Do not touch existing rows. The dump-scan acceptance check covers the audit tables alongside `tenants`.

## Consequences

- An audit entry cannot be searched, sorted or filtered by actor label, reason, context or IP address in SQL. The Phase 4 audit viewer filters on `occurred_at`, `action`, `actor_id`, `tenant_id` and `subject_id`, all of which are indexed or plain, and does anything else in memory.
- Losing a key makes the rows written under it unreadable while leaving their plain columns — who, when, what action, which tenant — intact. The audit trail degrades rather than disappearing. The key backup drill in Phase 3 deliverable 9 covers the keys.
- Phase 3 gains one constant to change and one read key to configure, and loses a data migration it would otherwise have needed for this table.
- The retention and archiving decision that decision 0007 defers now also has to say how long a retired key is kept, because rows outlive key rotations.

## History

- 2026-12-04 — Raised and drafted by Phase 1 task T-A2. Replaces the proposal that would have mirrored decision 0015 for this column, which the append-only rule makes impossible.
