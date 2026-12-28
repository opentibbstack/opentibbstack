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
  (AGENTS.md rule 1).** The directory held exactly one class when this was
  written, which Phase 3 deliverable 2's encryption service sits beside rather than
  replaces. Decision 0027 section 7 adds a second, `AddressPseudonym`.
- **No TOTP package is added.** `spomky-labs/otphp` and `pragmarx/google2fa` were
  considered and rejected: the algorithm is about 25 lines against a published RFC
  with published test vectors, and a product handling patient data does not take a
  supply-chain dependency for one function. A QR image is a separate approval under
  AGENTS.md rule 4; it was given on 2026-12-28 and is recorded in section 5. The
  algorithm itself is still OTS's own.

### 3. Parameters are fixed by interoperability, not by preference

SHA1, 6 digits, a 30-second step, and the previous and next step accepted. Several
widely deployed authenticator apps ignore the `algorithm` and `digits` parameters of
the Key URI format, so any other choice produces an app that silently generates codes
the server rejects. SHA1 is used as an HMAC key over an 8-byte counter, where its
collision weakness does not apply. The one-step window is RFC 6238 section 5.2's
recommendation; a wider one multiplies the guessing surface for no usability gain.

### 4. The provisioning URI never carries the email address

The `otpauth://` label is `identity:<id>`. AGENTS.md rule 11 bans personal data in
URLs, and the provisioning URI is a URL even when it is only shown as text. The cost is
a less readable entry in the person's authenticator app. The QR image of section 5
carries the same label and does not change it: an image of a URL is still a URL.

### 5. The QR image, and the library that draws it

Approved 2026-12-28, as the separate approval section 2 asked for.

- **The library is `bacon/bacon-qr-code` ^3.1** (BSD-2-Clause), with its one dependency
  `dasprid/enum` (BSD-2-Clause). It is required by `opentibbstack/core`.
- **Exactly one class may name `BaconQrCode\…`**, and it is
  `OpenTibbStack\Core\Identity\EnrolmentQrCode`. `skeleton/tests/Architecture/QrLibraryBoundaryTest.php`
  enforces that, with a probe, in the shape decision 0021 section 2 set for the WebAuthn library.
- **The encoder only.** The package's renderers, writers and image back ends are never used and are
  banned everywhere by the same test: they reach for `ext-gd`, `ext-imagick` and a font loader, and
  the SVG back end emits markup OTS has not read. Switching any of them on needs a new decision.
- **Error correction level `M`, and a four-module quiet zone.** Fixed here, as constants and not
  configuration, for section 3's reason: `M` is what authenticator apps are fed by every other
  issuer, and four modules is the quiet zone ISO/IEC 18004 requires.
- **Data crosses the boundary, not markup.** `Contracts\VerifiesSecondFactor::beginEnrolment()`
  returns `array{secret, uri, qr}`, where `qr` is `array{size: int, path: string}` or null: `size`
  is the SVG `viewBox` extent in module units including the quiet zone, and `path` is path data
  holding nothing but digits, spaces, minus signs and the letters `M`, `h`, `v` and `z`. The
  template renders both with ordinary escaped output. No raw Blade output, no data URI, no script
  and no request to another address (AGENTS.md rules 22 and 31).
- **The image is a credential, on the same terms as the secret.** It is the provisioning URI, so a
  photograph of it enrols an authenticator app. Never logged, never in a message, a cache key or a
  queue payload, and `Cache-Control: no-store` on every response carrying it.
- **It is built outside the database transaction** that shows the secret, so encoding never sits
  inside a lock on an identity row.
- **An image that cannot be made is an absent image.** `EnrolmentQrCode` never throws: any failure
  answers null and the page works as it did before, from the setup key. What is reported is the
  **class** of what went wrong and nothing else — a library's exception message may quote the content
  it failed on, which here is the URI and therefore the secret (AGENTS.md rule 11).
- **Nothing else changes.** The URI, its `identity:<id>` label, the secret, the parameters in
  section 3 and the enrolment rules are untouched. No migration, no new route, no new permission.
- **No test scans the image.** The suite proves the path draws the encoder's matrix, module for
  module. That a camera reads it is checked by hand.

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
- Send `Cache-Control: no-store` on every page that shows the secret, the provisioning URI or
  the QR image of it.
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
- 2026-12-28 — Section 5 added by task T12a, with Max's approval of the QR image and its
  library. Three sentences elsewhere updated to match.
- 2026-12-28 — Section 2 notes the second class in `Encryption/`, accepted with proposal 0007
  and recorded in decision 0027 section 7.
