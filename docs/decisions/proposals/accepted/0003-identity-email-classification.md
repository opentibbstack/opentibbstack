# 0003 — Classification of the identity email column

Status: Accepted, 2026-12-14. Recorded as decision 0017.
Date: 2026-12-11
Affects: 0005, 0006
Raised by: Phase 2 task T0, ahead of the landlord identities table (Phase 2 deliverable 1)

## Context

Phase 2 deliverable 1 puts central identity in the landlord database: logins, credentials, MFA, account type and tenant memberships. The login is an email address, and decision 0005 lists email in tier B — "Encrypted, with a hashed index for exact-match search". Rule 10 needs the column classified before the migration ships, so the classification has to be settled now rather than discovered in review.

Three facts set the shape of the answer, and none of them is a preference:

- **Sign-in needs a deterministic lookup.** The central login screen (deliverable 3) takes an email and must find at most one identity row for it. That is an exact-match lookup on an indexed column, and it runs before any session, any tenant and any permission exists. Scanning and decrypting every identity row per login attempt is not a lookup; it is a table scan on the one path that an unauthenticated attacker can hit at will, and the login rate limiting of deliverable 14 would be protecting a query whose cost grows with the size of the platform.
- **The two things that would make tier B treatment possible are Phase 3 deliverables.** The encryption service is Phase 3 deliverable 2 and the hashed index for exact-match search is Phase 3 deliverable 5. The key hierarchy they both need — master key, per-tenant data key, platform key for central data — is Phase 3 deliverable 1.
- **`AGENTS.md` rule 14 forbids building either early.** "Use only the framework's encryption service. Do not call cryptographic primitives directly and do not write your own." A Phase 2 keyed hash for an email index is a cryptographic primitive called directly, and a Phase 2 encrypter for the email column is a local encryption service. Both are rule 14 violations, and rule 1 — do not build ahead — says the same thing from the other side.

Against that, there is no production data before the v1.0 release gate. Every email in the identities table between now and Phase 3 is a developer account or a fake test account on a machine that holds no patient data. The exposure being discussed is real but it is time-boxed by construction, and the box closes inside the plan rather than after it.

This is the same situation decision 0015 settled for `tenants.name`, with one addition: `tenants.name` needs no index at all, and this column needs one for the whole of Phase 2.

## The decision proposed

Mirror decision 0015's shape, with the index stated explicitly:

- **`identities.email` is classified `encrypted + searchable`.** Tier B in decision 0005 terms. That is the agreed end state and it is what the column's classification says from the day the migration ships.
- **It is stored plain through Phase 2, with a unique index on the plaintext.** Plain is the shipped state, not the agreed end state, exactly as decision 0015 words it for `tenants.name`. The unique index is what makes "one identity per person" (Phase 2's goal) an invariant the database enforces rather than a check the application hopes it ran.
- **The plaintext unique index is case-insensitive under the configured collation, and that is not a property to rely on.** `skeleton/config/database.php` line 51 sets the landlord connection's charset to `env('DB_CHARSET', 'utf8mb4')` and line 52 its collation to `env('DB_COLLATION', 'utf8mb4_unicode_ci')`. No migration in `skeleton/database/migrations/landlord/` sets a charset or a collation, so a column on that connection takes the connection default. `utf8mb4_unicode_ci` is a `_ci` — case-insensitive — collation, so with the default in place `Max@Example.com` and `max@example.com` collide on the unique index and the lookup finds either from either. **Both values are read from the environment, so this is the default and not a guarantee:** a deployment that sets `DB_COLLATION` to a `_bin` or `_cs` collation gets a case-sensitive index, two rows where there should be one, and a login that resolves by exact case. This is the second reason the normalisation in the Phase 3 migration list below has to be an application function rather than a collation side effect — it must hold whatever `DB_COLLATION` is set to, in Phase 2 against the plaintext index and in Phase 3 against the keyed hash, which has no collation at all.
- **The migration docblock points at this decision, not at a justification of its own.** A `plain` classification needs a one-line justification in code under rule 10; the justification is a pointer to the accepted decision file and the phase that ends it.
- **Phase 3 re-wraps it onto the platform key and replaces the unique plaintext index with a unique hashed index,** by a new migration. No released migration is edited (rule 23).
- **Nothing else about the column changes.** No pattern-matched search on it, now or later: no `LIKE`, no prefix index, no `ORDER BY email` in SQL after Phase 3. Partial search over an identity's email is not a feature anyone has asked for, and rule 13 forbids an index that reveals name prefixes.
- **The interim does not widen tier C.** The closed list in decision 0005 is unchanged, and this file is not a precedent for any other plain personal-data column.

### What it needs from decision 0005

One sentence, and it is the same sentence decision 0015 already needed: a tier B field may ship plain in the phase before the encryption service exists, provided the end state is recorded in an accepted decision and the phase that ends the interim is named. Decision 0015 established that pattern for `tenants.name`; this proposal asks Max to confirm it applies to a second column rather than treating 0015 as a one-off. Nothing in the tier table moves and no new kind of field is added to tier C.

### What it needs from decision 0006

Permission for one unique index on plaintext email, for the duration of Phase 2 only. Decision 0006's standing rules are that exact-match search uses a hashed index and that no "starts with" index is stored in the database. A unique index on plaintext email breaks the first for one column and one phase, and does not touch the second. Decision 0006 also says not to put a hashed index on a field with very few possible values without a proposal; email is high-cardinality, so that rule is not in play here either now or in Phase 3.

### What the Phase 3 migration must do

This is the whole of the obligation this proposal creates, and it belongs with Phase 3 deliverable 11, which already re-wraps `tenants.db_password` and `tenants.name`:

1. **Add the hashed-index column** for email — a keyed hash of the normalised address, produced by the Phase 3 encryption service and the Phase 3 keyed-hash key, which decision 0006 requires to be separate from the encryption key.
2. **Normalise before hashing, and record the normalisation.** A keyed hash over an unnormalised address makes `Max@Example.com` and `max@example.com` two different identities. Whatever normalisation the Phase 2 login path applies before its plaintext lookup is the normalisation the Phase 3 hash must apply, and it has to be the same function in both phases or existing accounts stop being findable. This is the one thing in the migration that can silently lock a user out, so it needs a test that signs in an account seeded in Phase 2 after the migration has run.
3. **Backfill both columns for every existing row** — hash into the new index column, encrypt the address onto the platform key — in one migration, with the key reference recorded the way decision 0016 records it for audit rows.
4. **Add the unique constraint to the hashed index column and drop the unique index on the plaintext column,** in that order, so uniqueness is never unenforced in between. If the hash backfill produces a collision the migration must fail and name the row ids, not resolve it: two identities that normalise to one address is a data problem for a human.
5. **Switch the login lookup to the hashed index.** One query changes.
6. **Cover the column in the dump-scan acceptance check.** Phase 3's first acceptance check already scans a raw landlord dump for a seeded tenant name, database password and audit actor label; email joins that list.
7. **Touch no audit rows.** An email that reached `landlord_audit.actor_label` was encrypted on the way in (decision 0016) and audit rows are never re-wrapped.

## Consequences

Stated plainly, because the point of writing this down is that the gap is visible rather than discovered:

- **A landlord dump lists every account email on the platform until Phase 3.** Not a sample, not a hash — the address, in clear, with a unique index over it that makes extraction trivial. For a platform admin and a practice user that is a work email; for a patient account created in Phase 9 it would be personal data, which is why the interim has to end before any patient account exists, and it does: Phase 3 is six phases before Phase 9.
- **Decision 0005 layers 1 and 2 carry the gap** — the DB server reachable only from the app server, and encrypted disk and backups. That is the identical mitigation decision 0015 relies on for `tenants.name` over the identical window, and it is worth saying what it does not cover: it does not protect against a compromised SQL login, which decision 0005's own "what this does not protect against" section already states. Between now and Phase 3, a stolen landlord credential yields the email list.
- **The Phase 3 dump-scan acceptance check is where this stops being true.** Not the migration, not the deliverable — the automated check that scans a raw landlord dump for seeded plaintext and fails if it finds any. Until that check covers email and passes, the statement in the bullet above is still true, and no phase after Phase 3 may be signed off while it is.
- **An email address can appear in a log line until Phase 3 and must not.** The column being plain makes this easy to do by accident: a failed login, a validation error, a duplicate-key exception from the unique index. Rule 11 already forbids it; the rules-for-coders list below makes it explicit for this column, because a plain column is the case where the rule is easiest to forget.
- **After Phase 3, email cannot be sorted, range-queried or pattern-matched in SQL.** A platform-admin identity list (Phase 5) sorts and filters in memory, the same way decision 0015 leaves the tenant list.
- **Phase 3 deliverable 11 grows by one table and one index swap.** It is already a data migration over the landlord database, so this is more work in a migration that was always going to be written, not a new migration in a new phase.
- **Losing the platform key makes every email unreadable and every login unresolvable.** Worse than the tenant-name case: an unreadable tenant name is an inconvenience, an unresolvable login is an outage. The Phase 3 deliverable 9 key backup drill is the control, and this column is the reason that drill is mandatory rather than advisable.

### Rules for coders, if this is accepted

- Treat `identities.email` as encrypted data from now on, whatever the column currently holds: never log it, never put it in an exception message, a URL, a cache key, a queue payload, an analytics event or a committed test fixture (rule 11). A duplicate-key violation on the unique index is reported by row id, never by address.
- Identify an account by `id` in anything a human or a log file reads. The audit actor label is the one place an address may be stored, and it is encrypted on the way in (decision 0016).
- Do not encrypt or hash the column before Phase 3 deliverable 1, and do not write a local encrypter or keyed hash for it (rule 14).
- Do not add a second index on the plaintext column, and never a prefix, partial or functional index (rule 13).
- Normalise an address through one function, used by the Phase 2 lookup and the Phase 3 hash alike.

## Alternatives considered

### A. Encrypt and hash the email in Phase 2

This is what the end state is, built four phases early. Rejected, and not on grounds of effort: it needs an encryption service and a keyed hash before Phase 3 builds either, which is rule 14 directly and rule 1 behind it. The subtler cost is that a Phase 2 local encrypter becomes the thing Phase 3 has to migrate off, and a Phase 2 keyed hash fixes the normalisation and the key-separation choices of decision 0006 before the phase that is meant to make them. Building ahead here does not save Phase 3 work; it hands Phase 3 a second migration.

### B. Keep email plain permanently and treat it as tier C

Rejected for the reason decision 0015 gives for `tenants.name`: it widens a closed list for a column holding personal data, and asks every future reader to know that this one address column is the exception. It is also worse than the tenant-name case. A tenant name is sometimes an organisation's name; an email address is always attached to a person.

### C. Encrypt the email in Phase 2 and look up by decrypting every row

Rejected on the login path. An unauthenticated endpoint whose cost is linear in the number of accounts is a denial-of-service surface, and the rate limiting of deliverable 14 does not fix the shape of the query. It also still needs the Phase 3 encryption service to exist, so it buys nothing rule 14 allows.

### D. Store a plain, non-unique email and enforce uniqueness in the application

Rejected. It keeps the plaintext exposure in full, and gives up the one thing the index buys: the database refusing two identities for one address, concurrently, without the application being right. Strictly worse than the proposal on both axes.

### E. A separate login-identifier column, plain, with the email encrypted beside it

Considered and rejected as false economy. The login identifier would be the email, so the plaintext is still there under a different column name, and the table would hold the same address twice. It reads as a mitigation and is not one.

## Impact on security and upgrades

- **Security:** the interim leaves one email address per account in clear in the landlord database, mitigated by decision 0005 layers 1 and 2 only, for the window between the Phase 2 migration and the Phase 3 dump-scan check passing. No tenant database, no patient data and no clinical data is affected. After Phase 3 the column is tier B like every other address in the system.
- **Upgrades:** no public contract changes now. In Phase 3 the identity model gains a cast and a hashed-index attribute. A cast from and to `string` does not change the returned type, so under decision 0014 section 1 it is not a published-model change; a new hashed-index column that appears on the model's public surface is additive. Neither needs a further proposal, in the same way decision 0015 settled this for `Tenant::$name`.
- **Phase 3:** one hashed-index column, one backfill, one index swap and one query change inside deliverable 11, plus one entry in the deliverable 11 dump-scan check and one test that an account seeded before the migration can still sign in after it.
- **Phase 2:** no change to any deliverable. The migration ships the column plain with a unique index and a docblock pointing here.

## What this needs from Max

1. **Accept or reject the interim.** A plain, uniquely indexed email through Phase 2, encrypted and hashed in Phase 3 — the decision 0015 shape applied to a second column.
2. **Confirm decision 0005's reading.** Tier B may ship plain for one named phase when the encryption service does not yet exist, and recording it in an accepted decision file is what makes that legitimate rather than an unclassified column. Say whether that is now a general pattern or stays case-by-case.
3. **Confirm the decision 0006 exception.** One unique index on plaintext email for the duration of Phase 2.
4. **Confirm the Phase 3 obligation list.** Seven items above, to be added to Phase 3 deliverable 11 and its acceptance check by Max, not by a coder — `MASTERPLAN.md` is not AI-editable.
5. **Say whether this becomes a numbered decision file,** the way proposal 0001 became decision 0015. A coder reading Phase 2 needs one file to point a migration docblock at.

## Decision

Recorded as decision 0017.
