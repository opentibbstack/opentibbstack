# 0021 — Passkeys: the WebAuthn library, the relying party, and what is stored

Status: Agreed
Date: 2026-12-25
Affects: 0004, 0005, 0014, 0016, 0020

Raised by Phase 2 task T13, which ships passkeys as a second factor (MASTERPLAN
Phase 2 deliverable 5). Four questions had to be answered before a single ceremony
could be verified: whether OTS implements WebAuthn itself, which host the relying
party is, what a credential row holds, and who may enrol a second factor at all.

## Decision

### 1. OTS does not implement WebAuthn. The library is web-auth/webauthn-lib

- **Package: `web-auth/webauthn-lib`, constraint `^5.4`, resolved version 5.4.0,
  licence MIT** (Packagist `license` array and GitHub SPDX agree). Required by
  `packages/core`, because core is the only consumer.
- **Reason.** Verifying one assertion means parsing `clientDataJSON`, CBOR-decoding
  an attestation object, reading `authenticatorData` bit flags and attested
  credential data, decoding a COSE_Key, mapping COSE algorithm identifiers, and
  verifying an ECDSA or RSA signature: several hundred lines of parsing
  attacker-supplied binary where a mistake is an authentication bypass rather than a
  visible bug. Unlike RFC 6238 (decision 0020), no comparable set of published test
  vectors was found for this task, so an OTS implementation could not be proved the
  way `Encryption\Totp` is proved. This is the opposite answer to decision 0020 and
  for the opposite reason: that algorithm was 25 lines against published vectors,
  this one is not.
- **It brings 11 new packages**, measured by `composer require --dry-run` on
  2026-12-25: `paragonie/constant_time_encoding`, `spomky-labs/aes-key-wrap`,
  `spomky-labs/cbor-php`, `spomky-labs/pki-framework`, `symfony/polyfill-php81`,
  `symfony/property-access`, `symfony/property-info`, `symfony/serializer`,
  `symfony/type-info`, `web-auth/cose-lib`, `web-auth/webauthn-lib`. The ceiling of
  eight new packages was a working threshold set for this task, not a rule; it was
  exceeded and the overrun was accepted knowingly. The alternative with no
  dependencies, `lbuchs/webauthn`, had its last stable release (2024-07-04) about 18
  months earlier and carries 55 open issues against 3.
- **No open advisory** affects 5.4.0. Ten advisories exist against earlier versions,
  all fixed at or before 5.3.18. Eight of them are in attestation-chain and
  FIDO-metadata code, which section 5 keeps switched off, and two are in a
  passwordless fake-credential generator OTS does not use.
- **Two facts to watch.** Version 5.4.0 was released on 2026-12-24, the day before it
  was chosen, and the upstream default branch is 6.0.x, so a major release is in
  progress. Moving to 6.x is its own task with its own decision, and every upgrade
  reads the upstream changelog first.
- **No Laravel WebAuthn package.** `laragear/webauthn` and `asbiin/laravel-webauthn`
  were rejected on architecture, not quality: both ship their own migration, model,
  routes and auth guard, and OTS owns the table, the model, the audit trail and the
  session. Nothing before task T14 may call `Auth::login()`, and a package that
  hands over a guard is a second enforcement surface.

### 2. One class may name the library, and an architecture test enforces it

- **`OpenTibbStack\Core\Identity\PasskeyCeremonies` is the only class in OTS that may
  reference the library's namespace.** Everything else goes through
  `OpenTibbStack\Core\Contracts\VerifiesPasskeys`, whose every value crossing the
  boundary is a JSON string, so the library's option and response types never reach
  a published signature OTS would then have to version (decision 0014 section 2).
- **Enforced by `skeleton/tests/Architecture/PasskeyLibraryBoundaryTest.php`**, which
  scans `packages/*/src` and `skeleton/app` for the namespace outside a one-file
  allow-list and fails the check command. Deliberately **not** by an `allowIn` entry
  in `skeleton/phpstan-disallowed.neon`: the library calls its primitives inside
  `vendor/`, which `phpstan.neon` does not analyse, so a ban there would enforce
  nothing while looking as though it did.
- **This is not decision 0020 section 2 restated.** That rule is about calling a
  primitive; this one is about depending on a library. The primitive rule is
  untouched: nothing in task T13 goes into `OpenTibbStack\Core\Encryption`, and the
  isolation registry's witness that that namespace holds nothing but `Totp.php` stays
  true.
- **The attestation statement support is the none-only manager, and no FIDO metadata
  service class is named anywhere in OTS.** The boundary test asserts both.
  Switching either on needs a new decision.

### 3. The relying party is the canonical central host, and passkeys are off by default

- **The relying-party ID is `OpenTibbStack\Core\Tenancy\CentralHosts::canonical()`**,
  the first entry of `ots.central_hosts`. No new configuration key for it.
- **The expected origin is `https://` plus that host, from configuration only.** Never
  from `$request->getHost()`, `getSchemeAndHttpHost()`, `X-Forwarded-Host` or any
  other header (AGENTS.md rule 17). The scheme is the literal `https`: there is no
  legitimate `http` origin for a passkey. No port: `CentralHosts` refuses an entry
  carrying one, so an installation serving HTTPS on a non-443 port cannot use
  passkeys, and that is a stated limit rather than a surprise.
- **New key `ots.passkeys`, from `OTS_PASSKEYS`, default `false`.** Off by default
  because WebAuthn requires a secure context, so an HTTP development host would
  otherwise show a dead button, and because an off-by-default feature cannot break an
  existing deployment on upgrade.
- **The value must be a strict boolean or the application refuses to boot.** Laravel's
  `env()` casts only `true`, `false`, `(true)`, `(false)`, `empty` and `null`, so
  `OTS_PASSKEYS=1` would arrive as the string `"1"` and be truthy by accident.
- **Enabling passkeys while the canonical central host is the tenant domain space is a
  boot failure.** A relying-party ID is matched by domain suffix, so a credential
  registered for `ots.test` can be presented on every practice subdomain under it,
  and the central second factor would be reusable on a practice hostname. A
  deployment that wants passkeys puts a dedicated central host first in
  `OTS_CENTRAL_HOSTS`; `auth` and several other labels are already reserved.
- **Enabling passkeys while the canonical central host is an IP literal is a boot
  failure.** A relying-party ID must be a valid domain string; an IPv4 or IPv6
  literal is not, and the browser refuses the ceremony with an error the server never
  sees.
- **All refusals live in `OpenTibbStack\Core\Identity\PasskeyScope`**, in the shape
  `Tenancy\SessionCookieScope` set, called from `CoreServiceProvider::boot()`. Each
  message names the configuration key, the environment variable and what to change.
- **A passkey page on a central host that is not the canonical one renders a plain
  message with a link, and never redirects.** The session cookie is host-only, so a
  redirect between central hosts arrives with no pending session and sends somebody
  who has just typed their password back to the form. If the account also holds a
  confirmed authenticator-app factor, the page offers that route too.

### 4. What a credential row holds, and how it is classified

Table `identity_passkey`, one row per credential, many per identity, capped at ten.

- **`credential_id`: plain, justified, with a unique index.** A random handle the
  authenticator chose. It is not a secret and not personal data: it is transmitted in
  the clear in every `allowCredentials` list and is useless without the private key,
  which never leaves the authenticator. `varbinary(1023)`, because the WebAuthn
  specification fixes the maximum at 1023 bytes, and `varbinary` rather than
  `varchar` because it is bytes and a collation has no business touching it. The
  unique index is 1023 bytes, inside InnoDB's 3072-byte limit, so it covers the whole
  value and needs no prefix (which AGENTS.md rule 13 would forbid in any case).
- **`public_key`: plain, justified.** A COSE-encoded public key. Encrypting it
  protects nothing: it is public by construction, is never searched, and a stolen
  landlord dump holding it cannot produce a signature. AGENTS.md rule 12 governs key
  material that grants access; this grants none.
- **`label`: encrypted, not searchable.** User-entered free text ("Max's iPhone",
  "clinic reception key") so it can carry a person's name or a practice's. Stored
  through `OpenTibbStack\Core\Casts\EncryptedText`, no hashed index, nothing searches
  it. It is the only reason this table has a `key_ref` column, and Phase 3
  deliverable 11 re-wraps it onto the platform key.
- **`key_ref`: plain, nullable.** The name of the key that wrote `label`, never key
  material (decision 0016). Null is the application encrypter's key until Phase 3.
- **`sign_count`, `transports`, `created_at`, `updated_at`, `last_used_at`: plain.**
  A counter, a device class and timestamps. None says anything about a person.
- **No `aaguid` column and no user-verification column.** An AAGUID identifies an
  authenticator model and means nothing without a metadata service, which section 5
  keeps off. The UV flag is not required and not recorded.

### 5. Ceremony parameters

- **`attestation: none`**, and the server refuses any other format. Verifying
  attestation would need a FIDO metadata service, a trust store and a process for
  updating it, none of which any deliverable asks for, and the library's own advisory
  history is concentrated in exactly that code.
- **`userVerification: preferred`.** The password is the first factor and has
  already been verified. The server does not require the UV flag and does not record
  it. Requiring it would make the passkey a two-factor credential on its own and
  lock out every security key without a PIN.
- **`residentKey: discouraged`, non-discoverable.** The identity is known from the
  pending session, so every ceremony supplies `allowCredentials`. Discoverable
  credentials are what passwordless sign-in needs, and that is not what this is.
- **`excludeCredentials`** lists the identity's existing credential IDs, so an
  authenticator that already holds one for this account refuses to make a second.
- **Challenge: 32 bytes from `random_bytes()`, 300 seconds, single use, held in the
  session with its purpose (`create` or `get`), consumed before verification.** A
  challenge presented for the other purpose is refused as unknown. One challenge per
  session: each page load replaces the previous one, so a second tab invalidates the
  first, and a per-tab store would mean client-supplied state deciding which
  challenge is valid.
- **Sign counter.** A received counter above zero is accepted only from strictly
  below, by a compare-and-swap `UPDATE` whose affected-row count is checked. A
  received counter of zero is accepted only while the stored counter is still zero,
  which lets always-zero platform authenticators work without opening a replay
  window. A regression, meaning a stored counter above zero and a received counter
  that is not higher (zero included), is refused and is audited, after the signature
  has verified. The credential is not auto-disabled, because disabling it would let
  one replayed assertion lock a real person out of their own key.

### 6. Who may enrol a second factor, and what a pass is bound to

Enrolling any factor, time-based or passkey, from a pending session is permitted only
when the identity holds **no confirmed factor of either kind**, or when **this**
pending session has already passed a second factor inside its window.

Without this, a password holder could add a passkey to an account already protected
by an authenticator app, or an authenticator app to an account protected by a
passkey: a second factor added by somebody who only ever proved the first. The rule
lives in one class, `OpenTibbStack\Core\Identity\SecondFactorEnrolment`, which both
services ask. An **unconfirmed** time-based enrolment may always be finished, so that
an abandoned half-setup does not lock an account out of its own.

**A pass belongs to the sign-in that earned it.** Starting a new pending session
clears the pass, its method and any challenge. The pass also records the identity it
was earned for, and reading it returns nothing unless that identity is the pending
one. Without this, a browser that passed a factor as one identity and then entered a
password for another would carry the first pass into the second.

## Why

### Why a library here and our own code for TOTP

Decision 0020 declined a package for RFC 6238 on two grounds: 25 lines, and published
test vectors. Neither holds for WebAuthn. The parsing surface is far larger and every
byte of it is attacker-supplied, and no comparable vectors were found, so "we wrote it
and it passes the spec's own tests" is not a sentence anybody could say. Eleven
packages is a real cost, paid knowingly, against a failure mode that is silent
authentication bypass.

### Why the relying-party ID cannot be the tenant domain space

Suffix matching. A credential whose RP ID is `ots.test` is presentable to any origin
under `ots.test`, including every practice subdomain. Practices live on their own
subdomains so that one practice's hostname cannot speak for another, and a central
second factor reusable on a practice host would undo that in the place it matters
most.

### Why off by default

A secure context is required, a development host over HTTP is not one, and a feature
that cannot work on a contributor's machine should not be on there. It also means the
boot refusals above can be added without breaking an existing deployment.

### Why the public key is plain and the label is not

A public key is public, and encrypting it would protect nothing while adding a column
for Phase 3 to re-wrap. A label is a sentence a person typed, and people type names.

## Rules for coders

- Name `OpenTibbStack\Core\Contracts\VerifiesPasskeys` and never the library. One
  class, `Identity\PasskeyCeremonies`, is allowed to; `PasskeyLibraryBoundaryTest`
  fails the check command if a second appears.
- Do not switch on attestation verification or a metadata service. Both need a new
  decision, a trust store and a process for updating it.
- Build the relying-party ID and the origin from `CentralHosts::canonical()`, never
  from a request, a header or a generated URL.
- Treat `identity_passkey.label` as personal data: never log it, never put it in an
  exception message, a URL, a cache key, a queue payload or a committed fixture
  (AGENTS.md rule 11). `credential_id` and `public_key` are not personal data but are
  still not worth printing.
- No credential id, public key, label, challenge or raw response reaches an audit
  entry, in any column. `AuditContext` refuses a context key containing `key`, so a
  key spelt `public_key` is refused outright; do not work around it with a spelling.
- Consume the challenge before verifying anything, and refuse a challenge issued for
  the other purpose.
- Advance the sign counter with a compare-and-swap whose affected-row count is
  checked. A `SELECT` then an `UPDATE` lets two concurrent requests share one
  assertion.
- Audit a counter regression only after the signature has verified, and never
  auto-disable the credential.
- Ask `SecondFactorEnrolment` before enrolling any factor. Do not add a second copy
  of that rule to a controller.
- Starting a pending session clears every second-factor pass, method and challenge.
  A pass is read only for the identity that earned it.
- A refused ceremony answers one sentence with the same bytes, whatever the cause, and
  writes no audit entry until task T18 bounds it.

## Consequences

- `packages/core` takes its first third-party runtime dependency since Phase 0, and 11
  packages enter `skeleton/composer.lock`. Dependency review at each release now has a
  WebAuthn library in it, and its advisory history is in attestation code this
  configuration does not exercise.
- Phase 3 deliverable 11 gains one more column to re-wrap: `identity_passkey.label`.
  Its dump-scan acceptance check gains one seeded label to look for.
- Phase 4's security dashboard gains `identity.passkey_counter_regressed` to surface,
  beside `tenant.write_refused` and `tenant.job_refused`.
- A deployment that wants passkeys must put a dedicated central host first in
  `OTS_CENTRAL_HOSTS`, which also moves every generated URL onto that host, and must
  serve HTTPS on port 443.
- A development machine needs local TLS to exercise passkeys at all. The shipped
  default leaves them off, so nothing else changes.
- An installation that turns passkeys off while an identity holds only passkeys leaves
  that person unable to complete sign-in without an operator. Recovery codes and an
  operator reset are task T14.
- The endpoint is unthrottled until task T18, and nothing from Phase 2 is released
  before T18.
- Task T14 reads the pending identity, the pass time, the pass method and the pass
  identity to decide that somebody may be signed in, and refuses unless the pass
  identity equals the pending identity.

## History

- 2026-12-25 — Raised and drafted by Phase 2 task T13. The relying-party boot
  refusals, the strict boolean, the enrolment rule and pass binding of section 6, the
  package choice, and the dropped operation-count tests were decided by Overwatch on
  Max's proxy.