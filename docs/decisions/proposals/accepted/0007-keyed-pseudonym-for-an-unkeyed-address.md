# Proposal 0007 — A keyed pseudonym for an address that holds no account

Status: Accepted, 2026-12-28 (option B). Recorded as decision 0027.
Affects: decision 0020 (section 2, the HMAC boundary), AGENTS.md rule 14, and indirectly decisions
0005 and 0017.

Raised by Phase 2 task T18. Recorded in decision 0027 section 7.

## The problem

Task T18 has to make an address that holds no account behave exactly like one that does: the same
waits, the same status, the same body and the same hash cost. That needs a per-address counter in
Redis for an address with no identity id, and therefore a key derived from the address itself.

- The folded address in a cache key is AGENTS.md rule 11 outright.
- An unkeyed digest is rule 11 in practice: the address space is enumerable, so anybody who can read
  the keyspace can confirm any address they can guess.
- A keyed digest needs `hash_hmac()`, which decision 0020 section 2 permits in exactly one class,
  `Encryption\Totp`, and which says "Any other use of a primitive outside the encryption service needs
  its own decision."

Nothing in the framework provides a deterministic keyed derivation without a primitive.
`Crypt::encryptString()` is randomised by IV. `Hash::make()` is bcrypt, which is the cost this path
exists to avoid spending.

## Options

**A — do not key an unknown address at all.** Cover it with the per-browser allowance only. Cost: a
two-browser attacker can tell a known address from an unknown one, because a known address under a
wait refuses both browsers and an unknown address refuses neither. `Retry-After` and the wait sentence
would have to be dropped from `POST /sign-in` entirely, and the existing enumeration tests would have
to pin the residual difference rather than deny it.

**B — a second class in `Encryption/` that may call `hash_hmac()`.**
`Encryption\AddressPseudonym`, HMAC-SHA-256 over the folded address under a key that is not `APP_KEY`
and is not any data key, truncated to 16 bytes and hex encoded. The key comes from
`OTS_PSEUDONYM_KEY`, 64 hexadecimal characters, required at boot outside `local` and `testing`, never
in the database, the repository, a log line or error output (AGENTS.md rule 12). It encrypts nothing,
decrypts nothing and touches no key hierarchy, which is exactly the reading decision 0020 section 2
already applied to a time-based code. No change to `phpstan-disallowed.neon` is needed: the path
`../packages/core/src/Encryption/*` is already the single `allowIn` entry for the function.

**C — wait for Phase 3's encryption service.** Cost: Phase 2 cannot be released, because MASTERPLAN
says in three places that nothing from Phase 2 is released before task T18, and T18 would be
incomplete.

## Recommendation

**B**, with one addition: the pseudonym key is **separate** from every data key, and losing it costs
nothing but a reset ladder — which is why it may be generated per installation and never backed up.
That is the property that makes it a different kind of secret from the ones decision 0005 governs, and
it is the reason this is a narrow widening rather than a precedent for calling primitives wherever one
is convenient.

## Impact on security

It puts one more secret on the application server and one more file in the encryption namespace. It
removes an enumeration oracle that would otherwise survive the whole of Phase 2. It touches no data
key, no cipher and no key hierarchy, and a lost pseudonym key degrades a rate limit rather than any
stored data.

## Impact on upgrades

Rotating the key resets every unknown-address ladder and nothing else. No migration. No stored value
derives from it, so there is nothing for Phase 3 deliverable 11 to re-wrap.

## What was accepted

Option B, on 2026-12-28, with the key named `OTS_PSEUDONYM_KEY` and the class confined to
`OpenTibbStack\Core\Encryption\AddressPseudonym`. The isolation registry's witness for the per-tenant
key surface is updated to name both files in that folder.
