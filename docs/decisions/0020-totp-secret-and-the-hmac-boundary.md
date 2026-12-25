# 0020 — The TOTP secret, and calling HMAC before the encryption service exists

Status: Agreed
Date: 2026-12-25
Affects: 0005, 0016, 0017

Raised by Phase 2 task T12, which ships time-based one-time passwords (MASTERPLAN
Phase 2 deliverable 5). Two questions had to be answered before the first code could
be checked: where a shared secret is stored before Phase 3, and whether computing an
HMAC is "calling a cryptographic primitive" under AGENTS.md rule 14.

## Decision

### 1. The TOTP secret is encrypted from day one, under the application encrypter

- **Classification: `encrypted`, not searchable.** It is a credential, not personal
  data, and nothing searches by it. Stored through
  `OpenTibbStack\Core\Casts\EncryptedText`, which goes through the framework
  encrypter and calls no primitive (AGENTS.md rule 14 untouched).
- **No plain interim.** Decision 0017's interim for `identities.email` is not a
  precedent and says so in terms. A plain TOTP secret means one landlord dump yields
  a working second factor for every staff account on the platform, which is the
  failure `tenants.db_password` is encrypted to prevent.
- **`identity_totp.key_ref` is a plain, nullable, 32-character column** holding the
  name of the key that wrote the secret, exactly as decision 0016 defines it. Null
  means the application encrypter's key, which until Phase 3 deliverable 1 is
  `APP_KEY`. A reference the running code cannot resolve fails closed, with no
  fallback.
- **Phase 3 re-wraps it.** `identity_totp.secret` joins `tenants.db_password`,
  `tenants.name` and `identities.email` in the Phase 3 deliverable 11 data migration:
  re-wrapped onto the platform key, no index, in a new migration, never an edit to
  the released one (AGENTS.md rule 23).
- **No index on `secret`, now or later** (AGENTS.md rule 13).

The interim costs decision 0016 already records apply unchanged: `APP_KEY` cannot be
rotated without re-encrypting this column, and `APP_KEY` plus a landlord dump yields
every enrolled secret.

### 2. RFC 6238 is implemented in OTS, inside the Encryption namespace

- **`OpenTibbStack\Core\Encryption\Totp` may call `hash_hmac()`.** That path is
  already the single `allowIn` entry for `hash_hmac` in
  `skeleton/phpstan-disallowed.neon`; no change to that file is made or needed.
- **This decision records how AGENTS.md rule 14 is read; it does not edit the rule.**
  Rule 14 says not to call cryptographic primitives directly and not to write your
  own. It is read here as governing the encryption of data: ciphers, key handling and
  keys for data. A time-based code is a one-way derivation over a stored secret and a
  time step. It encrypts nothing, decrypts nothing and touches no key hierarchy.
  Exactly one class, `Encryption\Totp`, may call `hash_hmac()` on that reading. Any
  other use of a primitive outside the encryption service needs its own decision.
- **The secret is 20 bytes from `random_bytes()` (160 bits), Base32 encoded without
  padding.** `Str::random()` is not used for it: it yields letters and digits, not
  random bytes.
- **No cipher, no key derivation and no random-number generator is written by OTS.**
  `hash_hmac`, `hash_equals` and `random_bytes` come from PHP.
- **Creating `packages/core/src/Encryption/` in Phase 2 is not building ahead
  (AGENTS.md rule 1).** The directory holds exactly one class, which Phase 3
  deliverable 2's encryption service sits beside rather than replaces.
- **No TOTP package is added.** `spomky-labs/otphp` and `pragmarx/google2fa` were
  considered and rejected: the algorithm is about 25 lines against a published RFC
  with published test vectors, and a product handling patient data does not take a
  supply-chain dependency for one function. If a QR image is wanted later, the
  library for it is a separate approval under AGENTS.md rule 4.

### 3. Parameters are fixed by interoperability, not by preference

SHA1, 6 digits, a 30-second step, and the previous and next step accepted. Several
widely deployed authenticator apps ignore the `algorithm` and `digits` parameters of
the Key URI format, so any other choice produces an app that silently generates codes
the server rejects. SHA1 is used as an HMAC key over an 8-byte counter, where its
collision weakness does not apply. The one-step window is RFC 6238 section 5.2's
recommendation; a wider one multiplies the guessing surface for no usability gain.

### 4. The provisioning URI never carries the email address

The `otpauth://` label is `identity:<id>`. AGENTS.md rule 11 bans personal data in
URLs, and the provisioning URI is a URL even when it is only shown as text. The cost
is a less readable entry in the person's authenticator app; a later task may revisit
it together with a QR image.

## Rules for coders

- Treat `identity_totp.secret` as a credential: never log it, never put it in an
  exception message, a URL, a cache key, a queue payload or a committed test fixture
  (AGENTS.md rule 11). Identify a factor by `identity_id`.
- Write and read it only through `OpenTibbStack\Core\Casts\EncryptedText`.
- Set `key_ref` before the secret when filling a row: the cast reads it out of the
  attributes it is handed, and `forceFill()` assigns in order.
- Generate secrets with `random_bytes()`, never with `Str::random()`.
- Compare codes with `hash_equals()` over a fixed-length string, never with `===`.
- Refuse a replayed step in the database, with a conditional `UPDATE` whose affected
  row count is checked. A `SELECT` then `UPDATE` lets two concurrent attempts share
  one code.
- Send `Cache-Control: no-store` on every page that shows the secret or the
  provisioning URI.
- Do not add a second account-type check for the second factor. `VerifyCredentials`
  decides who may sign in, in one place (decision 0004).
- Do not widen the accepted step window, the digit count or the algorithm without a
  new decision.

## Consequences

- Phase 3 deliverable 11 gains one column to re-wrap and its dump-scan acceptance
  check gains one value to look for.
- `packages/core/src/Encryption/` exists from Phase 2 with one class in it.
- Until task T18, the code-entry endpoint is unthrottled. See the Open items table.
- The first factor is enrolled from the password-only pending session. See the Open
  items table.
- An identity that loses its authenticator has no recovery path until task T14 ships
  recovery codes, and no operator command clears a factor.

## History

- 2026-12-25 — Raised and drafted by Phase 2 task T12; reviewed and adjusted by
  Overwatch (rule 14 wording, `random_bytes`, no-store, URI label).