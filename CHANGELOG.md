# Changelog

All notable changes to OpenTibbStack are documented in this file.

The format is based on [Keep a Changelog 1.1.0](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Core and each module are versioned separately. Public contracts change only in a
major version, and a contract is marked deprecated for at least one minor release
before it is removed. Every release lists its changes, its migrations and its
upgrade steps.

## [Unreleased]

Phase 0 — Foundations, signed off. Phase 1 — Tenancy, signed off 2026-12-11. Phase 2 — Accounts,
roles and access, in progress. Nothing released yet.

### Added

- **Login protection: wait ladders, a shared second-factor counter and a bounded refused-attempt
  record** (task P2-T18, PR A1, deliverable 14, decision 0027). Eight `MASTERPLAN.md` open items said
  that every sign-in surface in Phase 2 was unthrottled and that nothing from the phase is released
  before this task. This is the first of three pull requests and it closes the throttling half.

  **Charge before work.** Every attempt is charged in one atomic Redis script that refuses while a
  wait is in force and otherwise counts the attempt, starts the wait it causes, and allows it. A
  counter read and then incremented lets any number of parallel requests read a count below the limit
  before any of them increments it; there is no gap here, and
  `tests/Feature/Identity/LoginLimitRaceTest.php` measures that twenty attempts made before any of
  them finishes allow exactly six at the password stage and four at the second-factor stage. A
  refused attempt reaches no bcrypt comparison, no HMAC over a shared secret, no signature check and
  no row lock, and is not counted. Laravel's `RateLimiter::hit()` is three round trips with that gap
  in it, and `RedisStore::increment()` sets no expiry, so neither is used.

  **Two ladders and one shared counter.** The password ladder gives five free attempts per account
  (`OTS_LOGIN_PASSWORD_FREE_ATTEMPTS`, 3 to 10) and the second-factor ladder three
  (`OTS_LOGIN_FACTOR_FREE_ATTEMPTS`, 1 to 10), then waits of 60, 120, 240, 480 and 900 seconds,
  staying at 900. Both are refused at boot rather than clamped, in `SessionDeadlines`' shape. The
  second-factor counter is **one key per account**, shared by `POST /sign-in/totp`,
  `/sign-in/passkey`, `/sign-in/recovery`, `/re-authenticate` and `/re-authenticate/passkey`, which
  is what `MASTERPLAN.md`'s task T17 row asked for: signing out to reach the code screen buys no
  second set of guesses. Confirming an **enrolment** is charged against a ladder of its own, because
  somebody enrolling an authenticator whose phone clock is wrong is not an attacker.

  **Every attempt is charged, including a correct password, with no refund.** Only a completed
  sign-in clears a password ladder, and only the ladder that sign-in went through — remembered on
  the server in `ots.pending_ladder`. Without that, somebody holding a password could write
  `identity.password_verified` rows without limit by never pressing Continue. A correct password
  clears nothing on the second-factor counter either, which closes the replace-the-pending-session
  bypass `MASTERPLAN.md`'s task T12 row describes.

  **An unknown address waits exactly as a known one does**, or the difference is readable off one
  response. Every address is keyed by a keyed derivation — `Encryption\AddressPseudonym`,
  HMAC-SHA-256 under `OTS_PSEUDONYM_KEY` with a purpose label in the message, accepting **proposal
  0007**, which Max accepted on 2026-12-28. An address in a cache key is `AGENTS.md` rule 11 and an
  unkeyed digest of one is the same thing in practice, because addresses are guessable. It is the
  second class in `OpenTibbStack\Core\Encryption`; `phpstan-disallowed.neon` is untouched, because
  that directory is already `hash_hmac`'s one `allowIn` entry, and the isolation registry's witness
  for the per-tenant key surface now names both files. Every value `EmailAddressInput` refuses shares
  one fixed handle.

  **A browser that has completed a sign-in keeps its own allowance** (`identity_known_browser`,
  cookie `ots_known_browser`), so somebody who knows only an address cannot keep its owner's usual
  machine out. One handle may carry rows for several identities, because a practice computer is
  shared, and the ladder is chosen by the pair. At most ten rows per account, ninety days enforced
  on the server from `last_seen_at`, and the **row id** rather than the handle reaches Redis. It buys
  a separate ladder and nothing else. `ots:set-identity-password` and `ots:reset-identity-factors`
  now delete an account's rows and clear its ladders, after their own transaction commits.

  **Three ceilings cap work rather than guesses** and never audit: `GET /sign-in/totp/enrol` 30 per
  account per 10 minutes, `POST /sign-in/recovery-codes` 5, `GET /handoff/issue` 20. **Three
  surfaces have no limit at all**: both sign-out routes, because a limit must never stop somebody
  ending their own session, and `POST /sign-in/continue`, because an attacker filling a counter must
  not stop the owner who has just passed a factor. The handoff **exchange** leg is deliberately
  unlimited too — it burns the browser handle on its first attempt whatever the answer, and a
  per-practice ceiling there would let one stranger block a whole practice.

  **The record is bounded by its shape.** `identity.sign_in_throttled` is written when a wait starts
  or grows — never one per attempt — with `stage` and `wait` and nothing else, and **nothing at all**
  for an address that holds no account. Ceilings write nothing. A failed audit write does not change
  the answer, because the wait is already in force and answering differently would say whether the
  account exists.

  **A wait answers 429** with one sentence saying how long, in whole minutes rounded up and in the
  singular at one, identically for a known, an unknown and a malformed address — asserted on status,
  body bytes, header and hash count. `Retry-After` carries the seconds. A client that asked for JSON
  gets the sentence and one flag, `"wait": true`; `public/js/passkey.js` reads that flag and renders a
  sentence of its page's own from a `data-wait` attribute, never anything from a response body, and
  leaves the button alone because the ladder is charged **before** the challenge is consumed, so a
  refused ceremony spends nothing.

  **No address, readable or digested, reaches a Redis key, a log line or an audit row**: login
  protection writes composed sentences naming a class or a setting rather than calling `report()`,
  because Laravel's formatter writes an exception's stack trace and a trace taken underneath
  `VerifyCredentials::verify()` carries the typed address as an argument.

  **And nothing a credential touches reaches a stack trace at all.** PHP writes the arguments of every
  frame into a trace, truncated at fifteen characters, unless `zend.exception_ignore_args` is on — and
  that is on in the shipped production `php.ini` and in nothing else, so with it off one reported
  exception from below `VerifiesCredentials::verify()` would write the typed address and the first
  fifteen characters of the password into the log. Every parameter that carries a password, a code, a
  token, a secret or an address now carries `#[SensitiveParameter]`, on the **published contracts** as
  well as the implementations so that an implementer sees the rule — which changes no signature.
  `tests/Architecture/SensitiveParameterTest.php` walks the two source trees by reflection and fails
  the check command on a missing one, with two probes and an exception list that is currently empty;
  `tests/Feature/Identity/SignInTraceTest.php` turns the setting off, fails the audit write during a
  sign-in with a correct password, and reads the log.

  **The two operator commands cannot fail after their own commit.** Clearing the ladders and forgetting
  the remembered browsers happens after the transaction, because Redis is not in it, and with no
  derivation key the shared password ladder is the one thing skipped — with one line naming the setting
  and saying the command succeeded. The address they read is now read inside the same `try`, so an
  unreachable database there is diagnosed like any other rather than throwing a driver exception with
  the connection details in its message.

  **It fails closed.** An unreachable Redis, and a missing or malformed derivation key, each answer
  503 on every sign-in surface and sign nobody in; the key refuses the boot outside `local` and
  `testing`. The counters live on the Redis **connection** and never on a cache store, because
  `SwitchTenantCache` moves the default store's prefix with the current tenant and this counter has
  to be one counter wherever it is asked.

  **Migration:** `2026_12_29_001200_create_identity_known_browser_table` (landlord), created empty.

  **Not in this release, and nothing promises otherwise:** the account lock, the unlock command and
  the notices (PR B); password rules (PR C); the per-IP layer, which cannot be deployed until trusted
  proxies are configured (A2).

- **A QR code on the authenticator setup page** (task P2-T12a). The follow-up decision 0020
  section 2 left to a separate approval under `AGENTS.md` rule 4: an image needs a library.
  `bacon/bacon-qr-code` ^3.1 (v3.1.1, BSD-2-Clause) and its one dependency `dasprid/enum`
  (1.0.7, BSD-2-Clause) were approved on 2026-12-28.

  **One class may name the library**, `Identity\EnrolmentQrCode`, pinned by
  `tests/Architecture/QrLibraryBoundaryTest.php` in the shape `PasskeyLibraryBoundaryTest` set for
  WebAuthn — with a probe, so the scan cannot pass by reading nothing. It uses the package's
  **encoder only**, at error correction level `M`, and the same test bans its renderers, writers and
  image back ends: those reach for `ext-gd`, `ext-imagick` and a font loader, and the SVG one emits
  markup this repository has not read.

  **Data crosses the boundary, not markup.** `Contracts\VerifiesSecondFactor::beginEnrolment()` now
  answers `array{secret, uri, qr}` — a contract change, approved because the contract is unreleased.
  `qr` is `array{size: int, path: string}`: the `viewBox` extent in module units, including a
  four-module quiet zone on every side, and SVG path data holding nothing but digits, spaces, minus
  signs and the letters `M`, `h`, `v` and `z`, one rectangle per run of touching dark modules in a
  row. The template renders both with ordinary escaped output — no raw Blade output, no data URI, no
  script, no request to another address — as inline SVG with black modules on a white ground
  whatever the browser's colour scheme, `role="img"`, an `aria-label`, 280 CSS pixels wide and never
  wider than the screen.

  **`qr` is a credential on the same terms as the secret**, because it is the provisioning URI: a
  photograph of it enrols an app. It is never logged and never put in a message, and it travels on
  the same `Cache-Control: no-store` response. The image is built **after** the transaction that
  shows the secret has committed, so encoding never sits inside a lock on an identity row.

  **An image that cannot be made is an absent image.** Any failure answers null, the page reads
  exactly as it did before this task, and the enrolment still finishes from the setup key. What is
  reported is the **class** of what went wrong and nothing else: the package's exception messages
  quote the content they failed on, which here is the URI and therefore the secret (rule 11).

  **Pest cannot scan the image.** What the suite proves is that the path draws the encoder's matrix
  module for module, that it holds only the allowed characters, that the same URI gives the same
  picture and a different secret a different one, that the page carries it on the first load and
  after a refused code with the key, the link and `no-store` intact and no external address on it,
  that an encoder failure leaves a working page with neither the secret nor the URI in the log, and
  that the code page, the sign-in screens and the account page never carry it. That a phone reads it
  and enrols the right account is checked by hand.

  The URI itself is unchanged, label `identity:<id>` and all, as are the secret, the enrolment rules
  and `Cache-Control: no-store`. No migration, no new route, no new permission.

- **Confirming it is you, before a sensitive action** (task P2-T17, PR B). The second half of
  deliverable 13, and the central host only. Decision 0026 section 13.

  **One route middleware, `ots.recent`.** A signed-in session whose last authenticator-app or
  passkey pass is older than **300 seconds** is answered with a `303` to `GET /re-authenticate`,
  and a request that expects JSON with **403** and one sentence — not `SessionEnded`'s 401, because
  the session is entirely valid and only a recent proof is missing. It is **not** an access
  declaration: `Access\RouteDeclarations` still counts four aliases, so a route carrying it declares
  exactly one rule and the pinned route table is unchanged. It sits in the middleware priority list
  immediately after `Access\RequirePermission` and immediately before `PreventRequestForgery`, so
  somebody with no identity or no permission meets that declaration's own answer and never a prompt
  that says the route exists.

  **Only `totp` or `passkey` counts. A recovery code does not** — the pair
  `Identity\RecoveryCodes::REPLACEMENT_METHODS` already names, for decision 0023 section 5's reason.
  An account whose only factor is a passkey, on an installation with passkeys off, cannot confirm at
  all and needs `ots:reset-identity-factors`; off the canonical central host it is told where its
  passkey works.

  **A fourth session vocabulary, `ots.recent_*`, owned by `Identity\RecentFactor`** and pinned to
  that one file by `GuardCallBoundaryTest`'s sweep. `ots.factor_at` and `ots.factor_method` are
  **not** reused and not moved: they answer *which factor opened this session*, which the Phase 4
  dashboard reads, they legitimately hold `recovery`, and they carry no identity.
  `Identity\SignInSession::complete()` records the pass instead — with the time the factor was
  **checked**, never the time of the Continue press, which may be ten minutes later — so the gate has
  one identity-bound source of truth. A sign-in by recovery code records nothing.

  **A sign-in challenge can never satisfy a confirmation, or the reverse**, because the two are not in
  the same place: `ots.passkey_challenge*` is cleared by a completed sign-in and the sign-in screens
  declare `ots.central:pending`, which a signed-in session does not satisfy. A challenge is bound to
  one account, consumed before verification, and replaced on every page load.

  **Single use still holds across both surfaces.** The authenticator path spends the same
  `identity_totp.last_step` column the sign-in does, so the code that just signed somebody in is
  refused — and the page says so before anybody types.

  **Per attempt:** the identity row is locked, the session's credential stamp is compared against it
  **under that lock**, the conditional write is made, and `identity.reauthenticated` is written in the
  same transaction; the pass is recorded only after the commit. If any of it fails, no pass is
  recorded. The actor is not pinned — the person is signed in, so `Audit\ActorResolver` resolves them
  from the guard, which is `identity.sessions_revoked`'s shape.

  **Nothing opens, ends or extends a session.** No guard call is added, and `ots.session_started_at`
  and `ots.session_version` are never written.

  **The way back is always `/account`**, nothing travels in a URL, and **a POST that was stopped is
  never replayed**.

  **No production route carries the alias in this release.** Task T16 (impersonation) is the first
  consumer; a test-only route proves the middleware, and `MiddlewareOrderTest` fails the check command
  the day a production route gains it. A refused confirmation writes no audit entry and all three
  routes are unthrottled until task T18, whose limiter must be keyed on the **account** so that one
  counter covers the sign-in second factor and this surface together.

  New published contract: `Contracts\ReAuthenticates`, four methods — `offersTotp()`,
  `passkeyOptions()`, `verifyCode()`, `verifyPasskey()`. New routes: `GET /re-authenticate`,
  `POST /re-authenticate` and `POST /re-authenticate/passkey`, all declaring the bare `ots.central`.
  No migration.

- **The practice picker: `/account` names the practices an account belongs to** (task P2-T11).
  Deliverable 4. Task T10 PR B gave `/account` a list of subdomains; this makes it the picker.
  No new route — a second URL would be a second place the membership list is rendered.

  **Each entry is the practice's name, with its subdomain as smaller secondary text**, both
  inside the one button so a screen reader reads both. Names are escaped by Blade and a long
  name wraps rather than widening the list. Only the signed-in identity's own memberships are
  listed.

  **Ordered by name, then by subdomain, in PHP and never in SQL.** Case is ignored on the name
  and the subdomain breaks a tie, so two practices sharing a name come out in one fixed order
  and every view of the page is the same bytes. No index and no `ORDER BY` on `tenants.name`
  was added, and none may be (decision 0015). The practices are still loaded in one query
  whatever the number of memberships.

  **Still no practice state, and still no automatic entry.** A suspended or exited practice is
  listed like any other and choosing it answers the one refusal sentence. A single membership
  renders the list rather than entering it: "Leave this practice" returns to `/account`, so an
  automatic entry would send somebody who had just left straight back in.

  **`Cache-Control: no-store` on `/account` and on both handoff refusals**, because the page
  now carries personal data. One method sets the header and builds both responses, so the page
  and the refusals that re-render it cannot drift apart; every refusal cause is still
  byte-identical for the same person.

  **Decided by Max on 2026-12-27, to be recorded as decision 0025**: every signed-in person,
  patients included, sees the names of their own practices. It supersedes the "named by
  subdomain and never by `tenants.name`" half of one bullet in decision 0024 section 8, and
  nothing else in that section. `AccountType::Patient` is still refused at the sign-in screen
  (deliverable 2), so there is no signed-in patient session to render the page for yet, and the
  sign-in rules were not touched; the picker reads no account type, so Phase 9 needs no change
  here.

  **Decision 0015 is unchanged.** `tenants.name` stays classified `encrypted`, with no index
  and no `ORDER BY`, and a practice name still reaches no log line, no exception message, no
  URL, no cache key, no queue payload and no audit entry. A test drives all four legs of the
  handoff and checks every response header, every log line and every audit column for the name.
  0015's reason for the classification — a solo practice is very often named after its
  practitioner — is now stated correctly in the code: the docblocks previously gave a reason
  0015 does not state, and said names are never shown on this page.

- **The handoff screens: choosing a practice, entering it and leaving it** (task P2-T10, PR B).
  The second half of deliverable 3. PR A shipped the mechanism behind
  `OpenTibbStack\Core\Contracts\HandsOffToTenant` and registered no route; this ships the six
  routes and the four pages, so a person can now sign in centrally and end up inside a practice.

  **Six routes.** `POST /handoff` and `GET /handoff/issue` declare `ots.central`;
  `GET` and `POST /practice/enter` declare `ots.practice:guest`; `GET /practice` and
  `POST /practice/sign-out` declare the bare `ots.practice`. The first routes in OTS on a
  practice host. `POST /practice/enter` is the one CSRF-exempt path, which the exemption test
  has pinned since PR A; sign-out carries an ordinary token, because the page that submits it
  is served by the same host.

  **`/account` lists the practices an account belongs to**, one form each, posting a membership
  id and never a tenant id or a subdomain. Each is named by subdomain and never by practice
  name (decision 0015), ordered by subdomain, with the practices loaded in one query —
  superseded by task P2-T11 above, which names the practice and orders by that name; the
  membership id, the one query and the absent state are unchanged. The list
  carries **no practice state**: a suspended practice is listed like any other, and choosing it
  answers the one refusal sentence. An account that is a member of nothing gets one plain
  sentence.

  **One refusal, one sentence, one set of bytes.** `That practice is not available.` with status
  422, re-rendering the account page in place, for every cause — a membership that is somebody
  else's, an id no row holds, a suspended or exited practice, a central host that cannot hand
  off, a handle that is not a handle. Asserted as whole-response equality across eight causes
  rather than claimed in a comment.

  **The issue page needs no JavaScript to work.** `public/js/handoff.js` submits the form that
  carries the token; the page also has an ordinary, always-visible **Continue** button rather
  than one inside `<noscript>`, because a script that is blocked, missing or broken leaves a
  `<noscript>` block silent. No inline script, no Vite, nothing from another host. The response
  carries `Cache-Control: no-store`, and all four legs carry `Referrer-Policy: no-referrer`.

  **A refused exchange answers the neutral not-found page with one stated difference.** The
  application layer may not name `Tenancy\NeutralNotFound` (decision 0014 section 4), so the
  controller throws `App\Exceptions\HandoffRefused` and `bootstrap/app.php` renders it through
  the same call the host gate makes: same status, same body bytes. The headers differ by the
  session and XSRF cookies, because this refusal happens after `StartSession` and an unknown
  host is refused before any session exists. The cookies are deliberately not stripped, and the
  difference is accepted: `GET /` and `GET /practice/enter` already confirm that a practice host
  exists. The exception is registered as **not reported** — the path is an unauthenticated POST
  and a reported exception would be a log a stranger can fill — and carries no token, handle, id
  or previous exception.

  **`HandsOffToTenant::leave()`**, one new method on an unreleased contract (approved by Max on
  2026-12-27, recorded in decision 0024). It ends the practice host's session, audits it with
  the practice on the entry, and answers the central origin to return to — the host the browser
  came from, or the canonical one. The host is read **before** the session is ended, because
  ending it is what throws it away, and the exchange now writes it back after signing a
  different person out, so somebody who has just entered is not later dropped on a central host
  they hold no session on.

  **Removed:** `Tenancy\HandoffHosts::canonicalPermits()`, which nothing called, and
  `Identity\HandoffSession::endHandoff()` with its key list, which nothing needs now that
  sign-out invalidates the whole store. `HandsOffToTenant::start()`'s docblock said an unknown
  central host was replaced with the canonical one; the code refuses it, and the docblock now
  says so.

- **Recovery codes, a credential version, and an audited operator reset** (task P2-T14, PR B). The
  rest of deliverable 5, and the answer to a debt decisions 0020 and 0021 both record: "no operator
  command clears a factor", and "turning passkeys off while an identity holds only passkeys leaves
  that person unable to complete sign-in without an operator" (decision 0023).

  **Ten single-use codes per identity, shown once.** 15 bytes from `random_bytes()`, Base32 (RFC
  4648) with no padding — 24 characters, shown in six groups of four. The first 8 are a plain
  **selector** and the last 16 are hashed with the framework hasher, which is what makes an attempt
  cost **one** hash comparison and one `SELECT` instead of one per stored code; a selector cannot be
  presented on its own, the same call decision 0021 section 4 made for `credential_id`. Single use is
  decided by the database, by an `UPDATE … WHERE used_at IS NULL` whose affected-row count is
  checked, in the same transaction as its audit entry.

  **Created by one explicit POST and nothing else.** Never a GET, and never inside a factor response
  — the four responses tasks T12 and T13 shipped are unchanged, so nobody is handed ten credentials in
  passing. The response carries `Cache-Control: no-store` and there is no route that shows them
  again. A whole set is hashed **before** the transaction opens and the identity row is locked inside
  it, so two creations cannot leave two sets. Measured on the development machine: ten bcrypt hashes
  at the shipped `BCRYPT_ROUNDS=12` take **1.84 s**, which is what that POST spends.

  **A sign-in is not completed while an identity holds no unused code.** MFA is mandatory for the two
  account types that may sign in, and a lost phone must not be a permanent lockout. It is the one
  refusal in `complete()` that leaves the pending session standing — every other one now **ends and
  audits it there**, rather than in the controller, because a refusal leaves a pass in the session and
  a pass is what permits enrolling a further factor.

  **A credential version closes the ten-minute window an operator could not reach.** New column
  `identities.credential_version`, raised in SQL by `ots:set-identity-password` and by
  `ots:reset-identity-factors`. `PendingSecondFactor::begin()` records the version the row held
  **before the password was compared**, so a change that commits while bcrypt is running leaves the
  session stale rather than current. One class, `Identity\CredentialVersion`, is asked by every step
  that shows or stores a factor secret, creates or spends a code, or completes a sign-in — under a
  lock on the identity row wherever the step writes. A session that cannot say which version it saw
  is refused, which is also what happens to every session pending when the migration runs.

  **Showing the authenticator secret turned out to be a write.** `beginEnrolment()` creates the factor
  row on its first call, so the whole method now runs inside one transaction that locks the identity
  row. Without it a session stale by a reset could plant a secret it knows, which the real person
  would then be shown on that screen.

  **Decision 0021's "an unconfirmed enrolment may always be finished" is narrowed, deliberately.** It
  may now be finished only while `SecondFactorEnrolment` still permits it, and storing a passkey
  discards an unconfirmed authenticator row in the same transaction
  (`identity.totp_enrolment_discarded`). Otherwise a password holder could finish an abandoned setup
  after a passkey had protected the account. `ots:set-identity-password` discards one too, because
  whoever held the old password may have been shown that secret. The abandoned-enrolment case in
  `SecondFactorEnrolmentTest` is unchanged and still passes.

  **A version mismatch is never a counter regression.** `identity.passkey_counter_regressed` is the
  only audited refusal in Phase 2 and the Phase 4 dashboard reads it as possible credential cloning,
  so `VerifyPasskey::advance()` tells a stale session apart from a compare-and-swap that affected
  nothing.

  **`ots:reset-identity-factors`**, interactive only: the identity by `--id` or a **hidden** address
  prompt, a required reason, and a confirmation that is the identity id retyped. In one transaction,
  under a lock on the identity row: the authenticator row, every passkey and every recovery code are
  deleted, the password is set to null and the version is raised, and `identity.factors_reset` carries
  the reason and **the counts that were really deleted** rather than the ones printed before the
  prompt.

  **One cell of the landing table changed.** A passkey-only account on an installation with passkeys
  switched off now lands on the recovery screen when it holds an unused code, and keeps the dead end
  when it does not. `ChoosesSecondFactor` gains `DESTINATION_RECOVERY`, `offersRecovery()` and
  `recoveryCodesRemaining()` under **accepted proposal 0006**; the wrong-host page keeps its own
  answer and gains a link, so nobody spends a code because they opened the wrong address. After a
  recovery pass, such an account is offered authenticator enrolment — the one factor it can use.

  **Audited:** `identity.recovery_codes_created`, `identity.recovery_code_used`,
  `identity.totp_enrolment_discarded` and `identity.factors_reset`. The first three keep the `system`
  actor where they are written from a pending session (decision 0022 section 3); the console actor
  writes the discard from `ots:set-identity-password` and the reset. No code, selector, verifier,
  label or address reaches any column, and the spend entry deliberately does not say how many codes
  are left. A refused code writes nothing until task T18 bounds it.

  **Not built:** no self-service way for a signed-in person to see or replace a set (Phase 5's user
  screens); no throttling (task T18); nothing that ends a session which is **already** signed in, so
  a reset takes an account back from the next sign-in onward and task T17 owes the rest. A reset that
  commits between the audit commit in `complete()` and `Auth::login()` still signs somebody in — one
  function call wide, and task T17's to close.

  **Migrations:** two landlord migrations — `identities.credential_version` (plain, default 1, no
  backfill) and `identity_recovery_code` (unique on `identity_id` + `selector`, both foreign-key
  actions restricting). Nothing new is encrypted, so Phase 3 deliverable 11 gains no column to
  re-wrap.

- **Passkeys as a second factor** (task P2-T13). WebAuthn, on the same pending state the password
  screen leaves behind (deliverable 5, decision 0021). **Not passwordless sign-in**: the password is
  still the first factor, and an accepted ceremony marks the same session mark a code does.

  **OTS does not implement WebAuthn.** `web-auth/webauthn-lib ^5.4` does, required by
  `packages/core` and bringing 11 new packages — the opposite answer from decision 0020's for
  RFC 6238, and for the opposite reason: that algorithm is 25 lines against published test vectors,
  this one is several hundred lines of parsing attacker-supplied binary for which no comparable set
  of published test vectors was found for this task. Exactly one class,
  `Identity\PasskeyCeremonies`, may name the library, enforced by
  `tests/Architecture/PasskeyLibraryBoundaryTest.php` rather than by `phpstan-disallowed.neon`,
  which would have looked like a rule and checked nothing: the library calls its primitives inside
  `vendor/`, which PHPStan does not analyse. That file is **unchanged**.

  **Off by default, and three boot refusals.** `OTS_PASSKEYS` defaults to false and must be a strict
  boolean, because Laravel's `env()` would turn `1` into a true-by-accident string. Turning it on
  refuses to boot when the canonical central host is the tenant domain space — a relying-party ID is
  matched by domain suffix, so such a credential would be presentable on every practice subdomain —
  or when it is an IP address. The relying-party ID and the origin come from configuration alone,
  never from a request or a header, and the scheme is the literal `https`.

  **Still nobody is signed in.** No `Auth::login()` in task T9, T12 or T13. An accepted ceremony
  marks `ots.second_factor_at`, `ots.second_factor_method` and `ots.second_factor_identity`; task T14
  reads all three plus the pending identity and is the only thing that may call the guard.

  **Enrolling a factor now needs more than a password, and this changed task T12 too.** Any factor —
  authenticator app or passkey — may be added only by an account that holds none of either kind, or
  by a session that has already passed one (decision 0021 section 6). Before this, a password holder
  could add a passkey to an account protected by an authenticator app, or the reverse: a second
  factor added by somebody who only ever proved the first. One class,
  `Identity\SecondFactorEnrolment`, answers it for both services.

  **A pass now belongs to the sign-in that earned it.** Starting a pending session clears the pass,
  its method and any challenge, and the pass records which identity earned it. This closes a hole
  that was **real in merged task T12 code**: `Session::regenerate()` keeps the session data, so a
  pass earned by one identity survived into the next sign-in in the same browser. It was latent while
  nothing read the mark, and would have stopped being latent the moment the enrolment rule above read
  it.

  **Parameters fixed by decision 0021:** `attestation: none`, `userVerification: preferred`,
  `residentKey: discouraged`, `excludeCredentials` populated. Constants, not configuration. The UV
  flag is neither required nor recorded, and there is no AAGUID column: with `none` the client zeroes
  it, and it means nothing without a metadata service, which stays off.

  **The challenge** is 32 bytes, five minutes, single use, held in the session with its purpose, and
  **consumed before verification** — one left standing after a failure is one somebody can grind
  signatures against. A challenge issued for one ceremony is refused at the other. One per session, so
  a second tab invalidates the first; that is documented rather than worked around, because a per-tab
  store would mean a client-supplied tab identifier deciding which challenge is valid.

  **The signature counter** advances only from strictly below, by a compare-and-swap whose
  affected-row count is checked. Zero is accepted only while the stored counter is still zero, which
  is what lets always-zero platform authenticators work without opening a replay window. A stored
  counter above zero with a received one that is not higher, zero included, is a regression: refused,
  and **the one audited refusal in Phase 2** — reaching it needs a valid signature over a live
  challenge, so it is bounded by possession of the private key. The credential is not auto-disabled,
  because that would let one replayed assertion lock somebody out of their own key.

  **What a row holds:** `credential_id` (`varbinary(1023)`, unique) and `public_key` plain,
  `label` encrypted. Backwards-looking until the reason: a credential id travels in the clear in every
  `allowCredentials` list and a public key is public by construction, while a label is a sentence
  somebody typed about their own device. Ten per identity, capped in the service because enrolment is
  reachable from a session that is unthrottled until task T18.

  **Audited:** `identity.passkey_enrolled`, `identity.passkey_verified` and
  `identity.passkey_counter_regressed`, by identity id, `tenant_id` null, context
  `{"second_factor":"passkey"}`, inside the same landlord transaction as the write. Showing a
  ceremony's options is not audited, and no other refusal is.

  **Where a password lands** is now a table, not a boolean: core answers it through
  `Contracts\ChoosesSecondFactor` and the application maps the slugs to routes. Two dead ends are
  told apart — "your passkey works on another address", which a person can act on, and "passkeys are
  switched off here", which only an operator can.

  **The browser half** is a static file, `public/js/passkey.js`, loaded with a relative path. No Vite
  entry and no npm package, so a contributor who has never run `npm install` gets a working screen.
  The ceremony options are a non-executable `<script type="application/json">` block; there is no
  inline script anywhere, so a later `script-src 'self'` policy needs no exception.

  **Two failures, told apart by whether a POST was attempted.** A browser-side failure — a
  certificate error, a cancelled prompt, a timeout — sent nothing and left the challenge unused, so
  the page says `PasskeyController::BROWSER_FAILURE` and the next click runs the ceremony again from
  a freshly built options object. A POST that was not accepted spent the challenge, because the
  server consumes one before it verifies, so the page says `PasskeyController::REFUSAL`, relabels the
  button `PasskeyController::RETRY` and reloads on the next click rather than starting a second
  ceremony with spent options. Every sentence and that label are server constants read from data
  attributes; the script holds no text of its own and shows no error name, message, status or body.
  Only the unsupported state leaves the button disabled.

  **Not built:** enforcement and recovery (task T14), throttling (task T18), attestation
  verification, and any Content-Security-Policy. Passkeys cannot be exercised on `http://ots.test` at
  all — WebAuthn needs a secure context — so `skeleton/README.md` carries the local-TLS steps and
  `.env.example` is unchanged.

  **Migration:** one landlord migration, `identity_passkey`, many rows per identity, unique on
  `credential_id` platform-wide, both foreign-key actions restricting.

- **The second factor: time-based one-time passwords** (task P2-T12). An identity can now enrol an
  authenticator app and answer a code with it (deliverable 5, decisions 0004, 0016, 0017 and 0020).
  Four screens on the central host, declared `ots.central:pending` — a **third mode** on
  `ots.central`, which admits a session that holds a verified password and nothing further.
  `ots.central:guest` would have served them to every stranger who can reach the host.

  **Still nobody is signed in.** There is no `Auth::login()` in this task either. An accepted code
  marks the session `ots.second_factor_at` beside task T9's `ots.pending_identity`, and that is
  all. Task T14 is the task that reads both marks and calls the guard, so `$request->user()` is
  still null and every refusal task T7 built answers unchanged. The one visible change to task T9
  is that an accepted password now redirects to the second factor instead of rendering a page
  saying the second factor did not exist; `auth/second-factor.blade.php` is gone.

  **RFC 6238 in OTS, not a package.** `OpenTibbStack\Core\Encryption\Totp` is the one class in OTS
  that calls `hash_hmac()`, on the `allowIn` path that was already in `phpstan-disallowed.neon` —
  that file is unchanged. Decision 0020 section 2 records why this is not an exception to
  `AGENTS.md` rule 14: a time-based code encrypts nothing, decrypts nothing and touches no key
  hierarchy. It is checked against RFC 6238 Appendix B's own test vectors, which is what let a
  dependency be declined for a product that handles patient data.

  **The secret is encrypted from the first row.** 20 bytes from `random_bytes()`, Base32 with no
  padding, stored through `OpenTibbStack\Core\Casts\EncryptedText` with a `key_ref` column
  (decision 0016). There is no plain interim: decision 0017's interim for `identities.email` is not
  a precedent, and a plain secret would mean one landlord dump yields a working second factor for
  every staff account on the platform. Phase 3 deliverable 11 re-wraps the column.

  **Parameters are fixed by interoperability, not preference.** SHA1, six digits, thirty seconds,
  one step either side. Several widely deployed authenticator apps ignore the Key URI format's
  `algorithm` and `digits` parameters, so any other choice silently produces codes the server
  rejects. They are constants, not configuration.

  **A code is used once, and the database says so.** The last accepted step is written with
  `WHERE last_step IS NULL OR last_step < :step` and accepted only on one affected row; a `SELECT`
  then an `UPDATE` would let two concurrent POSTs share a code. `<` and not `!=`, so an earlier
  step cannot be replayed after a later one. Finishing setup spends that step, so the same code
  cannot then sign in — the next one can.

  **Five refusals, one answer, three HMACs.** No factor enrolled, a factor whose setup was never
  finished, a value that is not six ASCII digits, a wrong code, and a replayed code all answer one
  sentence with the same bytes, and all five cost exactly three code computations and three
  `hash_equals()` comparisons, against a fresh dummy secret when there is no usable one. The loop
  has no early return. Unlike the sign-in dummy hash this one needs no cache: HMAC-SHA1 over eight
  bytes is not the cost bcrypt is. No wall-clock assertion anywhere; what is asserted is the count,
  and that the factor row is read exactly once per attempt.

  **The pending window is now enforced, at ten minutes.** Task T9 recorded `ots.pending_at` and
  said the first reader would decide what a stale one means. This is that reader, and it bounds the
  window in `PendingSecondFactor` so task T13's passkey screens inherit it. Measured from the
  password, not from the last request. Task T17 replaces the constant with a configured timeout.

  **Audited:** `identity.totp_enrolled` and `identity.totp_verified`, by identity id, `tenant_id`
  null, context `{"second_factor":"totp"}`, inside the same landlord transaction as the row change.
  Showing a setup key is **not** audited — nothing is usable until a code finishes setup — and a
  refused code writes nothing, for task T9's reason and more pressingly, because guessing six
  digits is high volume by nature. Task T18 owns the bounded failed-attempt record.

  **Not built:** enforcement, recovery codes and the acceptance check "a practice user without MFA
  cannot reach tenant data" (all task T14); passkeys (task T13); throttling (task T18); a QR image,
  which would need a new dependency. The setup key is text plus an `otpauth://` URI whose label is
  `identity:<id>` and never an address, on a response that sends `Cache-Control: no-store`. The
  first factor is enrolled from the password-only pending session, so whoever holds the password
  first can enrol their own authenticator — accepted for now, decided at task T14.

  **Migration:** one landlord migration, `identity_totp`, one row per identity, unique on
  `identity_id` with both foreign-key actions restricting.

- **Central sign-in, and the first credential** (task P2-T9). An identity can now be given a
  password and can type it at a screen (deliverable 3, decisions 0004, 0016 and 0017). Until this
  task every identity was inert: `ots:create-identity` writes `password = null` and said so —
  "T9 owes that, or every identity created here stays inert."

  **Nobody is signed in, and that is the design.** MFA is mandatory for practice users and
  platform admins from the first sign-in, with no grace period and no toggle (deliverable 5), and
  it arrives with tasks T12 to T14. So a correct password does **not** call Laravel's guard: the
  session is left holding "password verified, second factor pending",
  `$request->user()` stays null, and every refusal task T7 built still answers unchanged. No route
  reads that state, because no route accepts it — which is what keeps this to **zero new
  enforcement surface**. Signing somebody in and then refusing every screen until MFA is verified
  was rejected: the window between the two is the attack, and `actingAs` in a test would not set
  the flag, so every later test would exercise a path production never takes.

  **Five refusals, one answer, one hash.** An address no account holds, a wrong password, an
  account with no password, a stored value that is not a bcrypt hash, and an account type that may
  not sign in all answer the same sentence with the same bytes, and all five cost exactly one
  `check()`. The dummy hash that makes that true lives in the **cache**, keyed by hashing driver
  and cost: a first draft memoised it on a singleton, which under PHP-FPM is per request, so every
  refusal would have paid `make()` plus `check()` against one `check()` for a known account — the
  leak the dummy exists to close, only louder. A cache that cannot be reached computes one and
  costs two hashes, which is written down rather than discovered. No timing assertion is made
  anywhere: a wall-clock comparison is flaky, and a flaky test of a security property gets muted,
  so what is asserted is the number of bcrypt operations.

  **A stored value that is not a hash is not a credential.** `identities.password` is a plain
  column with no check constraint, and `BcryptHasher::check()` **throws** on a literal string when
  `hashing.bcrypt.verify` is true — a 500 on a screen a stranger can reach, for an account they
  could pick. The stored value is read through the hasher's own `info()` first, and anything it
  does not recognise is treated as no credential at all.

  **Two ordering defects found and closed.** `CentralRoute` checked for an identity before it
  checked for a current practice, which was harmless while both answers were the neutral page and
  stopped being harmless the moment the no-identity answer became a redirect: an anonymous request
  on a practice subdomain would have been sent to the sign-in screen, which confirms the subdomain
  resolves to a practice. And Laravel's CSRF middleware — now
  `Illuminate\Foundation\Http\Middleware\PreventRequestForgery` — is not in the framework's
  middleware priority list, and `SortedMiddleware` only reorders entries that are in it, so it
  answered **before** `ots.central` and `ots.can`: a POST with no token on a practice host was a
  419 where an unknown host gives the neutral 404. `bootstrap/app.php` now places both declarations
  ahead of it. No feature test can see that, because `PreventRequestForgery::handle()` returns
  early under the test runner, so `MiddlewareOrderTest` reads the priority list and the route's
  gathered middleware instead. `ots.public` deliberately stays where it is and
  `skeleton/README.md` records what that costs the first task that adds an `ots.public` POST route.

  **A fourth thing a route may declare, and it is still exactly one.** `ots.central:guest` is the
  central host rule with the identity requirement lifted, which is what a sign-in screen is.
  `ots.public` could not serve the screen: it "enforces nothing, and that is its whole job",
  including no host rule, so the form would have answered on every practice subdomain.
  `RouteDeclarations` validates the mode, so `ots.central:gust` fails closed instead of quietly
  reading as a bare `ots.central`.

  **No refused attempt is audited**, which is a decision rather than an omission. Decision 0007
  does not require it and `AGENTS.md` rule 18 lists a login rather than a refused one, while an
  unauthenticated POST that appends to an append-only table — with no rate limit until task T18 and
  no way to prune the table by design — is an unbounded growth path reachable by anyone who can
  reach the host. The failed-attempt record belongs with the rate limit, which is task T18.
  `identity.password_verified` is written **before** the pending state is stored, so a landlord
  database that cannot be written leaves the session untouched and the person is told the platform
  is unavailable rather than that their correct password was wrong.

  **The session cookie is host-only, enforced at boot.** A cookie scoped to `.ots.test` is sent to
  every practice subdomain, and the central session is cross-practice by nature. The refusal is in
  this task rather than in session security (deliverable 13) because of the clock: before now a
  session cookie carried nothing. An empty `SESSION_DOMAIN=` is refused as well as a domain —
  measured from `Illuminate\Support\Env`, which special-cases only `true`, `false`, `empty` and
  `null`, so a bare `KEY=` is the empty string and not null.

  **The first credential is set at a terminal.** `ots:set-identity-password <id>` takes the
  identity's **id** — tier C, safe in a shell history and a process list, unlike the address — and
  prompts for the password twice with the hidden-input fallback switched **off**, because that
  fallback re-asks with the value echoing. Two rules and deliberately only two: 12 characters
  minimum, and 72 bytes maximum, the second because bcrypt compares the first 72 bytes and Laravel
  only refuses longer values when `hashing.bcrypt.limit` is set, which it is not. Password rules
  are deliverable 14. A NUL byte and invalid UTF-8 are refused as well, and
  `NulByteHashingTest` records what PHP 8.4 really does with the former rather than asserting it
  from documentation: `password_hash()` throws `ValueError`, `password_verify()` answers false, and
  `Hash::make()` turns the first into "Bcrypt hashing not supported." — a sentence that would send
  an operator looking for a broken PHP build. That file started in `tests/Unit`, where Pest binds
  no application, and one of its assertions passed because every `Hash::` call threw
  `RuntimeException('A facade root has not been set.')`; measuring nothing and passing is worse
  than failing, so it is a feature test.

  **One published class**: `OpenTibbStack\Core\Contracts\VerifiesCredentials`. The answer is a
  bool with no reason, because a reason handed to a caller is a reason a template eventually
  renders. Everything else — the session keys, the account-type rule, the dummy hash, the audit
  actions — is internal.

  There is **no password reset**, and the stock `passwords` broker is gone from `config/auth.php`
  with it: it named a `password_reset_tokens` table no migration creates, so the first caller of
  `Password::broker()` would have met a missing table rather than an answer.

- **Deny by default for routes, and the gate that answers a permission** (task P2-T7). A route is
  reachable because it declares exactly one of three things — `ots.public`, `ots.central` or
  `ots.can:<permission>` — and the first code in OTS that reads a grant row to permit or refuse
  anything (deliverable 10, acceptance check "a route with no declared permission is refused, and
  CI fails if such a route exists", decisions 0004 and 0018). Until this task a permission
  existed, a built-in role held it, and nothing asked.

  **The refusal is on the router's event, not in middleware.**
  `OpenTibbStack\Core\Access\RefuseUndeclaredRoutes` listens to `RouteMatched`, so the check runs
  for every route the router matches — whatever its group, prefix, priority or package, and
  before the middleware pipeline is built. Middleware cannot ask this question: global middleware
  runs before the router dispatches, so there is no matched route to read, and group middleware is
  "a check a later route can be added outside of", which is the failure `ResolveTenant` already
  names for the host rule. A declaration is read through `gatherMiddleware()` **minus** the
  route's exclusions, so `->withoutMiddleware('ots.can')` counts as declaring nothing: excluding
  the check is not a way to pass it. A controller's own middleware is read the same way, which is
  what makes "routes and controllers" one mechanism.

  **Five refusals, and one of them is a 403.** Signed in, inside the practice and short the
  permission answers 403 through the new published `OpenTibbStack\Core\Exceptions\AccessDenied`:
  that requester is already known to belong here, and "not found" would send a colleague to the
  wrong question. No identity, no current practice, a central screen reached on a practice
  subdomain, and a route that declares nothing or two things all answer with the byte-identical
  neutral page. `ots.can` refuses before it reads anything when no practice is current, so no
  tenant model ever falls back to whatever connection happens to be configured.

  **The central membership is asked first.** `TenantPermissions` resolves an identity's
  permissions in two steps: the landlord `identity_tenant` row, then the practice's own
  assignments and grants. No membership row means no permissions and the practice's database is
  not read at all — which is what makes a dangling `role_assignments.identity_id` grant nothing,
  the gap the T4 migration and `RoleAssignment` both recorded and both said this task would close.
  Roles are additive, a grant naming a permission the installed code no longer offers is dropped
  on the read and therefore denies, and the answer is memoised per `(practice, identity)` for the
  request and **not cached further**: nothing writes a role, a grant or a membership yet, so a
  cache entry could not be invalidated by anything.

  **One hook for every ability check.** `Gate::before` answers a registered permission from the
  same resolver, so `Gate::allows()`, Blade's `@can` and `authorize()` cannot drift from
  `ots.can`. It returns true or falls through, never false, so an ability an application defines
  for its own reasons is untouched. The registry is read at the first check and never at boot,
  which is where task T3 wants it sealed.

  **Two checks in the check command.** `RouteTableDeclarationTest` fails when a registered route
  declares nothing, two things, or a permission the registry does not offer — and when a
  declaration is found in a middleware group or in the global stack, which would declare for
  every route at once and make the whole rule pass while checking nothing. It pins the route
  table as an exact list and proves each refusal on probe routes, because a scan over two routes
  would otherwise be vacuous. `RoutesConfigCoreInternalTest` closes the open item MASTERPLAN
  carries from the Phase 1 security review: a file under `routes/`, `config/` or `bootstrap/`
  that names a core internal class outside a short reviewed list now fails the check command,
  where Deptrac reads none of those folders. The published namespaces — including
  `Models\Landlord`, which `config/auth.php` names on purpose — are matched by the same
  expression Deptrac's `CoreInternal` collector uses.

  **Two undeclared framework routes found and closed.** `filesystems.disks.local.serve` defaulted
  to true, which registered GET and PUT `/storage/{path}` over `storage/app/private` with no
  declaration and no way to add one. Nothing in OTS has ever used them; the option is now false,
  and file storage is Phase 7 (decision 0010).

- **Built-in roles, and the first writer of a role row** (task P2-T5). A practice created by
  `ots:create-tenant` now comes out with `Tenant Admin`, `Doctor` and `Staff`, their permission
  grants, and **no users** — the Phase 2 acceptance check carried forward from Phase 1
  deliverable 4 (deliverables 7 and 15, decisions 0004, 0018 and 0019). Step 7 of
  `OpenTibbStack\Core\Tenancy\CreateTenant`, a documented no-op since Phase 1, is now
  `OpenTibbStack\Core\Tenancy\SeedTenantDefaults`.

  **Six grant rows, from four permission names.** `Tenant Admin` holds all four core
  permissions; `Doctor` and `Staff` hold `core.memberships.view` and nothing else. Seeing who
  works in this practice is the minimum a colleague list needs and touches no clinical data,
  and everything that would really separate a doctor from a receptionist is a permission no task
  has approved — inventing one here would be inventing a requirement (`AGENTS.md` rule 3). The
  consequence for Phase 5 deliverable 6 is recorded rather than discovered: those two roles reach
  the memberships screen read-only and no roles screen at all, so that screen needs a
  view-without-manage state. The list lives in `OpenTibbStack\Core\Access\BuiltInRoles`, in code
  and not in rows, pinned by an exact-list test.

  **A second maintenance window, disjoint from the first** (decision 0019). `CreateTenant` holds
  a tenant `suspended` for the whole of its work, where the write gate refuses every statement
  but a plain SELECT, so seeding runs inside `TenantMaintenanceKey::forTenantSeed()`. That window
  permits **one verb into two tables**: a plain `INSERT ... VALUES` into `roles` or
  `role_permissions`, with no modifier between `INSERT` and `INTO`, no schema qualifier on the
  target, no `SELECT` at any depth and no `ON DUPLICATE KEY UPDATE`. Not `role_assignments`:
  seeding creates no users, and that is enforced rather than intended. The schema window gains
  nothing — it still refuses a role-table INSERT — so neither purpose can do the other's job, and
  the table list sits in the gate, in core, where growing it is a reviewed diff and needs its own
  decision.

  **Five statements, and the ids are read rather than returned.** A multi-row INSERT returns no
  ids, and every form that would avoid reading them back — `INSERT ... SELECT`,
  `ON DUPLICATE KEY UPDATE`, `REPLACE`, `INSERT IGNORE` — is a form decision 0019 refuses. A plain
  SELECT was always permitted, so the seeder reads. `built_in` is read with them: a row carrying a
  built-in name with `built_in = 0` is a custom role or a hand edit, and seeding refuses rather
  than granting onto it. Idempotency is on the unique keys, not on the reader's good behaviour.

  **The catch the roles migration said the first writer owed.** MySQL builds its duplicate-key
  message out of the colliding value, which on `roles.name` is a role name, so no `QueryException`
  from either role table is rendered, attached or passed to `report()`: it becomes a
  `TenantSeedingRefused` carrying `DriverDiagnosis`'s SQLSTATE and error number and nothing else.
  No refusal, log line or audit entry anywhere on this path names a role — ids only, which is
  Max's standing rule for the plain `roles.name`.

  **Audited, and the audit can fail the creation.** One `tenant_role.created` entry per seeded
  role, by role id, with `built_in` and the permission names in its context; one
  `tenant_role.permission_granted` for a grant added to a role that already existed. The rows
  commit in a tenant transaction and the entries are written in a landlord one, because two
  databases cannot share a transaction — so a failed audit write fails step 7, and step 7's
  rollback drops the tables, which takes the committed rows with them. No un-audited role row
  survives (`AGENTS.md` rule 18). `TenantCreationStep` gains one additive case, `Seeding`.

  **Nothing re-seeds an existing practice.** A tenant created before this release has empty role
  tables, and no command fixes that: whether a later change to a built-in role's permission set
  should reach existing practices is the open question the T4 migration already recorded, and T5
  is not the task that answers it. Nothing is enforced yet either — the permission gate is a later
  task, so a seeded grant changes no answer, and a permission held by nobody still denies
  everybody.

- **Tenant roles, and the first tenant migration** (task P2-T4). Each tenant database now holds
  three tables — `roles`, `role_permissions` and `role_assignments` — created by the first
  migrations ever to live in `skeleton/database/migrations/tenant/` (decisions 0004 and 0018,
  Phase 2 deliverable 6). `CreateTenant` already ran that folder through `TenantMigrations` inside
  a tenant that is still `suspended`, so the new tables arrive through the write gate's existing
  schema maintenance window and nothing about the gate changed.

  **A role's permissions are rows, not a column.** Decision 0018 left that choice to this task.
  `UNIQUE (role_id, permission)` makes seeding and copy-from-base idempotent in the database rather
  than in a writer's good behaviour, a grant is a row an audit entry can name, and Phase 4's
  field-level deny has somewhere to put a column. The grant rows deliberately get no model: the
  published tenant models are `OpenTibbStack\Core\Models\Tenant\Role` and `…\RoleAssignment`, and
  `OpenTibbStack\Core\Access\RoleGrants` is the one door onto the grants.

  **A role assignment carries the central identity's id with no foreign key**, because the identity
  lives in the landlord database, reached by a different MySQL account. The database therefore
  cannot tell that an `identity_id` names a real person, which is asserted as a gap rather than
  claimed as a guarantee. There is still no shadow user row in any tenant database.

  **Fail closed in both directions.** `RoleGrants::assertRegistered()` is the check every writer of
  a grant owes — no writer exists yet, seeding is task T5 — and `Role::grantedPermissionNames()`
  drops a stored name the installed code no longer offers, so a removed permission denies instead
  of resolving. The row is left alone and the dead grant is reported once per process per role and
  name, by id and sanitised permission.

  **A role name stays in its row.** `roles.name` is plain, and a custom name is free text a practice
  typed, so it may hold a person's name: it never reaches a log line, an exception message, an audit
  entry or a context bag. One gap is recorded as a gap — MySQL's own duplicate-key message carries
  the colliding name, and the writer that lands in task T5 or T6 owes the catch that replaces it.

  Nothing is granted and nothing is checked yet: no role exists until tenant seeding, and no
  permission is enforced until the gate. A permission held by nobody denies everybody, which is the
  correct state for a schema that ships before its roles.

- **The permission registry** (task P2-T3). Core now holds the set of permissions the installed
  code offers, in code and not in rows (decision 0018, Phase 2 deliverable 9). A permission exists
  because `OpenTibbStack\Core\Contracts\Permission::named()` was called in a provider, so the set
  is identical in every tenant, shows up in a diff, and can be read with no database and no
  tenant — which is what the Phase 2 check "a route with no declared permission is refused, and CI
  fails if such a route exists" will need when task T7 arrives.

  **A name is `owner.resource.action`**, exactly three segments, lowercase a–z, 0–9 and the hyphen,
  at most 120 bytes and 40 per segment, no leading digit, no hyphen at a segment edge and no two
  hyphens in a row. Checked byte-wise, with the one copy of the grammar in `Permission` — the
  discipline `EmailAddress` sets, and the reason it sits in `Core\Contracts` rather than in a
  tidier internal helper is that a published class may not reach an internal one (decision 0014
  section 4) and a module declaring a permission has to reach the grammar. The group a permission
  is listed under is **derived** from the first two segments, so a name cannot claim one group and
  sit in another.

  **The owner segment is enforced, not conventional.** A provider declares its `owner()`, and the
  catalogue refuses any permission whose first segment is not that owner, so the first segment can
  be read as a statement of ownership — which is what Phase 6's per-tenant enable and disable will
  filter on. The owner `core` is reserved: core's own provider is the one the catalogue
  **constructs**, so a module returning the same string is refused. Identity is never a string a
  module could copy.

  **Four core permissions, and exactly four:** `core.roles.view`, `core.roles.manage`,
  `core.memberships.view`, `core.memberships.manage`, pinned by an exact-list test. Each subject is
  split view/manage because deny by default only means something if reading and changing are
  separately grantable. `core.identities.*`, `core.impersonation.start`, `core.audit.view` and
  `core.settings.manage` are deliberately absent: MASTERPLAN names no permission string anywhere,
  so each later name is approved in the task that ships its surface.

  **Fail closed.** `has()` is false for an unknown name *and* for a malformed one and never throws,
  because the gate will call it on every request and an exception there invites a catch that
  swallows into an allow. `get()` throws `UnknownPermission`, whose message repeats no part of the
  name — a lookup string may have come from a request — and hands it back sanitised instead, the
  shape `SubdomainRefused` uses. The registry **seals** itself on the first read and refuses a
  later registration, and a **refused** registration leaves it unusable rather than half-built:
  half a module's permissions is a permission set nobody reviewed.

  **It grants nothing and checks nobody.** No role, no user, no tenant, no database, no cache and
  no gate: who holds what is per tenant and is tasks T4 and T5, and the gate is task T7. A
  permission that exists and is held by nobody denies everybody, which is the right state for a
  registry that ships before its roles.

  New published surface, versioned from here (decision 0014 section 2, `AGENTS.md` section 10):
  `Core\Contracts\Permission`, `Core\Contracts\ProvidesPermissions`,
  `Core\Contracts\PermissionRegistry`, `Core\Enums\PermissionNameRefusal`,
  `Core\Exceptions\PermissionNameRefused`, `Core\Exceptions\DuplicatePermission`,
  `Core\Exceptions\PermissionOwnerMismatch`, `Core\Exceptions\UnknownPermission` and
  `Core\Exceptions\PermissionRegistrySealed`. The implementation,
  `Core\Access\PermissionCatalogue`, is internal.

- **The first membership writer** (task P2-T2b). `ots:add-identity-membership <tenant> [identity]`
  gives one identity access to one practice and audits the write. It is the first code path that
  ever writes the `identity_tenant` table, which task T1 shipped with no writer at all. It grants
  no role: what an identity may do inside a practice lives in that practice's own database
  (decision 0018), and a membership only records that access exists.

  **Two ways to name the identity, and only one of them is an argument.** The `identity` argument
  is an id; omitting it makes the command prompt for an email address, which runs the same checks
  in the same order as `ots:create-identity`, from the same pure function, and is never echoed
  back (decision 0017). Only the prompt path needs an interactive terminal — a run that passes the
  id works under `--no-interaction` — which is a narrower consequence than
  `ots:create-identity`'s. The tenant is resolved through `TenantSelection`, by `id` or
  `subdomain` and nothing else; the practice name is never matched and never printed
  (decision 0015).

  **The tenant's state is read under a row lock, inside the transaction.** `active` and
  `read-only` permit a membership being added; `suspended` and `exited` refuse it. The allowlist
  is an explicit list in the writer and deliberately **not** `TenantWorkStates`, which answers two
  other questions — may background work run, and may a statement write — and whose list must not
  quietly decide who may be given access to a practice. The row is read again by id with
  `lockForUpdate()` once the transaction is open, so a practice suspended between the tenant being
  resolved and the insert is refused, and a tenant row deleted in that window is refused as
  `tenant_absent` rather than reaching the foreign key. Nothing the command read before the prompt
  decides anything. `TenantWriteGate` does not apply to landlord writes, and the statement names no
  protected table, so `StatementPolicy`'s refusal of `FOR UPDATE` on the append-only audit log is
  untouched.

  **No pre-check, as in task T2a.** A duplicate pair is refused by the released unique index over
  `(identity_id, tenant_id)` and a missing identity by the released foreign key, both after the
  attempt; the colliding membership is then looked up to name it by `id`. The two are told apart by
  the driver error number — `AddIdentityMembership::DUPLICATE_KEY` (1062) against
  `FOREIGN_KEY_MISSING` (1452) — and never by the SQLSTATE, which is 23000 for both. With the
  tenant row read and locked inside the same transaction, a 1452 can only be the identity side of
  the row. No `QueryException` from this table is rendered, attached or passed to `report()`.

  **The row and its audit entry are one landlord transaction**, so an entry that cannot be written
  takes the membership with it. `identity_membership.added` carries the membership row id as
  `subject_id`, the tenant as `tenant_id` — unlike an identity, a membership *is* about one
  practice — and a context of the identity id. `identity_membership.add_refused` is written
  outside the rolled-back transaction, tolerating its own failure, with a null `subject_id` and
  one of five slugs: `duplicate_membership`, `identity_absent`, `tenant_absent`, `tenant_state`,
  `write_failed`. A refusal that reached nothing writes nothing. No entry carries an address in any
  column, encrypted or plain.

  **No removal path, no account-type change, no password and no sign-in.** Both foreign keys
  restrict on delete, and per-tenant suspension (task T15) adds a column to the membership row
  rather than deleting it.

- **The first identity writer** (task P2-T2a). `ots:create-identity <type>` creates one central
  identity in the landlord database, with no password and no tenant membership, and audits the
  write. It is the first code path that ever writes the `identities` table, which task T1
  shipped with no writer at all.

  **The email address is prompted for, never passed as an argument.** `identities.email` is
  classified `encrypted + searchable` (decision 0017), and an argument is written to the shell
  history and visible in the process list — the same trade `ots:create-tenant` makes for the
  practice name, and the same consequence: the command refuses `--no-interaction`. The address
  is never echoed back, in a success line or a refusal, and **a duplicate is reported by the
  existing row's `id`**, which is one of the two tests task T1 recorded against this task.

  **No driver text ever leaves the writer.** MySQL builds its error 1062 message out of the
  value that collided, which on this column is an email address, and T12b's binding masking
  does not touch the driver's own reason. So a `QueryException` from this table is never
  rendered, never attached and **never passed to `report()`** — the one place
  `ChangeTenantState` reports one, `OpenTibbStack\Core\Identity\CreateIdentity` reports
  `DriverDiagnosis::of()` instead. A duplicate is told from a foreign-key failure by the driver
  error number off `errorInfo`, not by the SQLSTATE, which is 23000 for both;
  `DriverDiagnosis::errorNumber()` is public for that.

  **The row and its audit entry are one landlord transaction**, so an entry that cannot be
  written takes the identity with it. `identity.created` carries the row id as `subject_id`, a
  null `tenant_id` — an identity belongs to the platform and not to a practice — and a context
  of the account type and the fixed slug `none` for the credential. `identity.create_refused`
  is written outside the rolled-back transaction. No entry carries an address in any column,
  encrypted or plain.

  **Edge checks on the address**, in `OpenTibbStack\Core\Identity\EmailAddressInput`, a pure
  function with no I/O: invalid UTF-8 is refused *before* normalising, because
  `mb_strtolower()` substitutes bytes rather than failing; whitespace and control characters
  are refused *before* normalising, because `trim()` strips ASCII whitespace only and U+00A0
  and U+3000 are invisible in a terminal; the 254-character limit is measured *after*
  normalising, because lowercasing can change the count; and the shape is checked last, with
  `FILTER_VALIDATE_EMAIL`. A refusal names the reason and, for the length, the count — never
  the value.

  **ASCII addresses only, in Phase 2**, recorded rather than discovered:
  `FILTER_VALIDATE_EMAIL` knows nothing of SMTPUTF8 or punycode, so an internationalised local
  part or domain is refused. `skeleton/README.md` says so and a test pins it.

  **The account type is set once.** `Identity` refuses a change on its `updating` event and
  again in `performUpdate()`, which also covers `saveQuietly()` and `updateQuietly()`; both
  throw the new published exception
  `OpenTibbStack\Core\Exceptions\AccountTypeIsSetOnce`, which carries the row id and nothing
  else. A query-builder `UPDATE` is not covered — `identities` is not a protected table — and
  that gap is asserted as a gap.

  `Identity` **stays totally guarded**: `$guarded = ['*']` with an empty `$fillable`, and the
  writer fills a new row with `forceFill()` in one file. Opening `$fillable` was rejected on a
  measurement — listing even one attribute ends the totally-guarded state, after which
  `fill()` silently discards `account_type` instead of throwing, which is weaker than what
  `AccountTypeColumnTest` already pins.

  **One class is added to a published namespace, and only one.** `AccountTypeIsSetOnce` is in
  `Core\Exceptions` because the published `Identity` model throws it, so an application saving
  a model it owns can meet it and must be able to catch it by name. Everything else the task
  adds is `CoreInternal` and sits in `Core\Identity`: `CreateIdentity`, `EmailAddressInput`,
  `EmailAddressRefusal`, `IdentityCreationRefusal` and `IdentityCreationRefused`. Nothing
  outside core can reach the writer that throws the last of those, so publishing it would have
  frozen a Phase 2 shape for identity creation as versioned surface for no caller.

  No migration. No membership, no account-type change, no suspension, no password reset, no
  MFA and no sign-in: an identity created here cannot sign in until task T9 ships central
  sign-in and a way to set a first password.

- **The account type on the central identity** (task P2-T2). A `varchar(16)` `account_type`
  column on `identities`, NOT NULL with no default, holding the four types decision 0004 names
  through the new published `OpenTibbStack\Core\Enums\AccountType` cast; a MySQL `ENUM` was
  built first and rejected, because MySQL gives a NOT NULL `ENUM` an implicit default of its
  first value.

- **The real-tenant tests stopped rebuilding the landlord schema** (task P2-T0d). The suite runs
  in 192 seconds instead of 371, measured on the same machine over 2317 tests, with no assertion
  weakened and none removed. Three changes, each measured on its own:

  **`Tests\Support\CleansLandlordRows`**, the fourth landlord trait. A test that provisions a real
  tenant runs DDL, so MySQL commits any transaction under it and task P2-T0c's rollback cannot
  isolate it; those 22 files kept the full refresh, which was 219 tests paying 0.62 seconds each
  for a drop-every-table and a migration run. The trait replaces it with four DELETEs —
  `identity_tenant`, `identities`, `tenants`, `failed_jobs`, children first — in both setUp and
  tearDown, and it needs no statement-policy bypass because none of those tables is protected. It
  never touches `landlord_audit`, which is append-only (`AGENTS.md` rule 20), and never
  `migrations`, which would send the next test back to a rebuild. Group B measured 260 seconds
  before and 139 after.

  **The two unreachable-landlord cases left `SubdomainResolutionTest`** for
  `tests/Feature/SubdomainLandlordUnreachableTest.php`. They call `DB::purge()`, and holding them
  held all 51 of that file's tests on the full refresh: 40.5 seconds became 13.8 for the same
  tests, assertions unchanged.

  **`MigrationLockRedisDownTest` caps the connect timeout** it was already waiting out. Pointing
  the lock connection at a closed port was documented as an immediate refusal and measured as a
  four-second wait per test; `timeout => 0.2` on the same configuration call took the file from
  19.2 seconds to 4.5. The port is still closed and the refusal path is the same one.

  **Seventeen assertions in six files were rescoped, none weakened.** With the audit log no longer dropped between
  tests, a count over the whole `landlord_audit` table is a count of every earlier test in the
  process. Each one now counts the entries after the test's own `$landlordAuditBaseline`, which is
  what the rest of the suite already did; inside one test the only writer after that baseline is
  the code under test, so every count, list and context assertion is the one that was there. Eight
  of them were found by a `--order-by=random` run, which is now part of this task's evidence: the
  suite passes 2317 tests in both the default order and a shuffled one.

- **The landlord test schema is migrated once per run, and each test's rows are rolled back**
  (task P2-T0c). `Tests\Support\RollsBackLandlordRows` wraps a test in a landlord transaction
  instead of rebuilding the schema, `MigratesLandlordOnce` and `LandlordSchemaState` build it
  once per process, and `OpenLandlordTransaction` fails any test that loses its transaction to
  DDL, a `DB::purge()` or a reconnect rather than letting it pass over committed rows.

- **The central identity schema and its landlord models** (task P2-T1). The `identities` and
  `identity_tenant` tables, the published `Identity` and `IdentityTenant` models on the
  landlord connection, `OpenTibbStack\Core\Identity\EmailAddress` as the one normalisation
  every lookup and every write folds through (decision 0017), and `config/auth.php` pointed at
  the identity provider — with no write path, no sign-in and no admission check anywhere.

- **Tenant status report** (task T12). `ots:tenant-status` prints one line per tenant: its
  state, whether its schema is current (`current`, `behind (n)`, `not migrated`, `unreachable`
  or `not checked`) and the orphan finding keys for that tenant. It closes the MASTERPLAN open
  item asking for "which tenants are behind" in the shape of the task T6a orphan detector, and
  it composes that detector's `OrphanReport` rather than deriving an orphan a second way.

  **It writes nothing**: no `CREATE`, `DROP`, `GRANT` or `ALTER`, no write to the `tenants`
  table, no state change, no migration run, no audit entry — for the reason
  `ots:tenant-orphans` gives — and no migration lock, because the lock exists to stop two
  writers and a report that cannot be got during a migration run is missing when it is most
  wanted. A tenant is never left current.

  It names a tenant by `id` and `subdomain` and by nothing else: never the practice name
  (decision 0015), never the database name, never the MySQL account, never anything from
  `db_password`, which the list query does not select. Leftovers with no tenant row are counted
  in a footer line that points at `ots:tenant-orphans` for the names. `--tenant` narrows what
  is printed and what the exit code answers for, never what is classified; `--skip-schema` and
  `--skip-accounts` each leave an axis out, and neither absence is ever reported as a clean
  result. `TenantMigrations::statusFor()` is the new read that answers the schema axis, inside
  each tenant's own database as that tenant's own account, taking no maintenance window.

  OTS still configures no connect timeout for tenant connections, so the driver default
  applies; `skeleton/README.md` carries the worst case and a MASTERPLAN open item hands the
  decision on a bounded timeout to Max.

- **Undoing a Phase 1 change** (task T12), a `skeleton/README.md` section saying what an
  operator can and cannot undo after a failed creation, a failed or interrupted state change,
  a tenant migration run and a landlord migration run. There is deliberately **no tenant
  rollback command**: MySQL does not roll back DDL, nothing in OTS runs `down()` across many
  practice databases, and a per-tenant rollback command belongs with the phase that ships the
  first tenant migration.

- **Tenant state commands** (task T11). `ots:set-tenant-state <tenant> <state>` moves one
  tenant between the four lifecycle states, with a reason that decision 0008 requires, audited
  centrally, and never printing or logging the practice name (decision 0015) or the reason.
  `OpenTibbStack\Core\Tenancy\TenantStateTransitions` is the one place that says which moves
  exist: the three decision 0008 names, plus three moves back that are a recorded task T11
  build choice, and no move out of `exited` at all. The set fixes the order the states are
  passed through — `suspended` and `exited` are reached from `read-only` and from nowhere else
  — and does not limit how quickly an operator passes through that order.

  **A resumed tenant is migrated before anything is admitted for it.** `ots:migrate-tenants`
  covers active and read-only tenants by default, so a tenant coming back from `suspended` can
  be behind on schema. The command runs its pending migrations **while the row still holds the
  state it is leaving**, through the task T10 maintenance window that only `TenantMigrations`
  may open, and writes the new state last — and writing the state is the only thing that
  admits a request, a queued job or a scheduled turn, each of which reads the landlord row for
  its own unit of work without a cache. Which moves migrate is one derived predicate over
  `TenantWorkStates` and no list of states: the tenant is leaving a state that admits no work
  for one that does, so `active → read-only` never runs DDL on a tenant that is still serving.
  Every change holds `ots:lock:migrate-tenants` with no flag to skip it, and because one tenant
  is one unit of work with no refresh point inside it, ownership is re-checked after the
  migration and before the state is written.

  A failure leaves the old state: unreachable, a failed migration, a lost lock, a row that
  went, or a state something else changed meanwhile. The state and `tenant.state_changed` are
  one landlord transaction, a migrating move brackets its cross-connection work with
  `tenant.state_change_started`, and every refusal that attempted something writes
  `tenant.state_change_failed`.

  **A task T10 gap is closed with it.** The write gate's window permitted an INSERT or a DELETE
  whose target was the migrator's own table, and `StatementText::identifierAfter()` stopped at
  the first identifier — so `migrations.some_table` read as `migrations` and a statement aimed
  at another table in another schema satisfied a check meant for `migrations`. The qualifier is
  now reported with the name, so a qualified target is never the migrator's own table. The
  tenant-resolution cache question that `SubdomainTenantFinder` left to this task is answered
  there in writing: no cache.

- **Tenant-aware iteration, jobs and schedule** (task T9). The queue becomes the fourth
  surface that follows a tenant, a queued job that cannot run as its own tenant fails and is
  recorded, scheduled work can run once per tenant safely, and the stale-tenant defect task
  T7 recorded is fixed.

  **A tenant lives for one request and no longer.** `ResolveTenant` forgets the current
  tenant on the central-host branch — a central request holds no tenant, so it now *holds
  none* rather than merely failing to set one — and in a `terminate()` step, so all four
  registered switch-tenant tasks run their `forgetCurrent()` when a request ends. Under
  PHP-FPM, which is how OTS runs (decision 0002), this was unreachable; it mattered for
  anything serving more than one request per process. The task T7 **tripwire is replaced by
  three tests of the correct behaviour** — no tenant current after a request, the neutral
  not-found page on the central host whatever ran before it, and the session still written
  under the tenant's own prefix — never relaxed (`AGENTS.md` rule 27). Two assertions in the
  T7 sequence test and three in `SubdomainResolutionTest` asserted the defect in passing and
  are inverted; one of those three would have passed **vacuously** after the fix
  (`null?->state` is not `Active`), so it now reads the state inside the request instead.

  One ordering is load-bearing and is a property of where the middleware is registered:
  `bootstrap/app.php` prepends `ResolveTenant` to the global stack, Laravel terminates route
  middleware first, and `StartSession` is in the `web` group — so the session is saved under
  the tenant's prefix before the prefix goes back to central. A test asserts the session key's
  prefix so moving either middleware fails rather than silently losing every tenant session.

  **The queue carries its tenant in the queue name, not only in the payload.**
  `AGENTS.md` rule 8 is about the Redis list a job sits on: `OpenTibbStack\Core\Tenancy\TenantQueue`
  composes `ots-t-<id>`, `ots-t-<id>:<lane>` for an explicit `->onQueue('high')`, and
  `ots-central` for work that is not a tenant's. The central name is a name rather than an
  absence for the same reason `TenantCachePrefix` uses `ots:central:` over the empty prefix.
  `Tests\Isolation\Cases\QueueIsolationCase` joins the isolation matrix, so **`queue` moves
  from pending to proved** in `Tests\Isolation\IsolationRegistry`, and four of the five
  surfaces in MASTERPLAN Phase 1 deliverable 5 now follow a tenant. File storage is the fifth
  (Phase 7).

  **The enforcement is a queue driver, and it never reads the connection's default.**
  `OpenTibbStack\Core\Queue\OtsRedisQueue` (driver `ots-redis`, with `OtsRedisConnector`)
  overrides `getQueue()` and `getQueueRedisKey()` rather than `resolveQueue()`, and that
  choice is the whole of it. Both of those evaluate `enum_value($queue) ?: $this->default`
  *before* anything else sees the argument, and `$this->default` is baked in when the
  connection is first resolved — so on a connection resolved before any tenant was current, a
  plain `dispatch($job)` is indistinguishable from a dispatch that asked for the central queue
  by name, and the job goes to the central queue silently. That was measured: the test
  resolves the connection before making a tenant current precisely so an implementation
  reading `$this->default` fails it. Three rules on the raw argument — nothing asked for means
  the current tenant's queue; `TenantQueueName::Central` is this class's own decision for a
  job that opted out; a caller's string is routed, then used unchanged if it is already this
  tenant's or the central one, **refused** if it is another tenant's, and treated as a lane
  otherwise. An off-pattern lane is refused rather than dropped, because dropping it would
  move work to a queue the caller did not name and say nothing.

  `OpenTibbStack\Core\Tenancy\SwitchTenantQueue` is registered as the fourth switch-tenant
  task and **enforces nothing** — its own docblock, `config/multitenancy.php` and
  `skeleton/README.md` all say so. It writes the current tenant's queue name into
  configuration, which is what a plain `queue:work` reads at start and what an operator sees;
  it cannot be the enforcement because `QueueManager` caches connections and offers no way to
  purge one. It is registered so the queue appears in the isolation registry alongside the
  other surfaces, and `tests/Feature/TenancyConfigTest.php` and
  `tests/Feature/TenantQueueNameTest.php` pin the driver, which is the thing that would
  actually break isolation if it changed.

  **A job that cannot run as its own tenant fails and is recorded.**
  `OpenTibbStack\Core\Queue\MakeQueueTenantAware` subclasses spatie's action and overrides one
  method, `findTenant()`. The vendor implementation calls `$event->job->delete()` **before**
  throwing, and `Illuminate\Queue\Jobs\Job::fail()` returns early on a deleted job — so a
  refused job left no `failed_jobs` row, fired no `JobFailed` event and ran no `failed()`
  callback: a practice's work vanished with one line in a worker log. The override fails the
  job first, then writes a `tenant.job_refused` audit entry, then throws.
  `OpenTibbStack\Core\Queue\TenantJobGate` asks four questions and any one of them refuses:
  is there a tenant in the payload, does that tenant exist, does the queue the job arrived on
  agree with the payload (**symmetrically** — a tenant-aware job found on `ots-central` is
  refused too, which is what makes the connector's central-by-default fallback safe), and does
  the tenant's state permit background work. At dispatch, a tenant-aware job with no tenant
  current is refused outright: it is not queued centrally, it is not queued at all. A job
  whose class cannot be resolved is treated as tenant-aware, which fails closed.
  `isTenantAware()` is deliberately **not** overridden: the parent decides awareness by
  unserialising the payload, and `unserialize()` is banned in OTS code.

  **New published surface:** `OpenTibbStack\Core\Exceptions\TenantJobRefused` and
  `OpenTibbStack\Core\Enums\TenantJobRefusalReason` (`no_tenant_at_dispatch`,
  `no_tenant_in_payload`, `tenant_not_found`, `queue_tenant_mismatch`, `state_not_servable`).
  The exception carries the tenant id, the reason and the queue name and **nothing else** — no
  practice name (decision 0015), no payload, no driver message (`AGENTS.md` rules 11 and 12).
  Both are versioned; changing them needs a proposal.

  **One source of truth for which states permit background work.**
  `OpenTibbStack\Core\Tenancy\TenantWorkStates` says `active` and `read-only` do, `suspended`
  and `exited` do not, and both callers take it from there: the queue gate, and
  `TenantSelection::defaultStates()`, which `MigrateTenantsCommand::defaultStates()` now
  delegates to. A test pins the three equal, so a state can never permit a scheduled run and
  refuse a queued job. A `read-only` tenant's job **runs** — refusing the write it then
  attempts is the read-only write gate, which is task T10's for every write path.

  **The T3a selector is extracted and shared.** `OpenTibbStack\Core\Tenancy\TenantSelection`
  is `ots:migrate-tenants`'s own selection logic lifted out, with the same refusals and the
  same words: `--tenant` by id or subdomain only, a value matching nothing refuses the whole
  run, `--state` validated against `TenantState`, ids sorted, a practice name never matched.
  It takes the caller's closing sentence as an argument so `ots:migrate-tenants` keeps
  "Nothing was migrated." `MigrateTenantsSelectionTest` passes unchanged, which was the
  faithfulness criterion.

  **Per-tenant work has a helper and a command base class.**
  `OpenTibbStack\Core\Tenancy\TenantIteration` makes each tenant current through spatie's
  `execute()` — so the make-current, forget and restore-on-throw mechanics are the package's
  code, not a second implementation — forgets around the whole run as well, records one
  `TenantIterationResult` per tenant, and carries on past a failure unless asked not to. Ids
  in, one `find()` per tenant inside the loop, so **no landlord cursor is held open** while
  the work runs; `eachOf()` is the entry point for a caller that already holds a
  `TenantCollection`, through spatie's `eachCurrent()`.
  `OpenTibbStack\Core\Console\RunsForEachTenantCommand` is the command base class: three
  options, the table, the exit code. It is an abstract class rather than the trait first
  planned, because a trait nothing in core uses cannot be analysed (PHPStan `trait.unused`)
  and core ships no per-tenant command yet. Spatie's `Commands\Concerns\TenantAware` is not
  used: it cannot filter by state, it selects with `->cursor()`, and a `--tenant` value that
  matched nothing is a warning with a success exit code.

  `routes/console.php` documents how to register such a command on the scheduler and
  schedules nothing: Phase 1 has no per-tenant scheduled work, and inventing some would be
  building ahead.

  **The suite's Redis dependency widens to the queue**, and `phpunit.xml` moves
  `QUEUE_CONNECTION` from `sync` to `redis`: the sync driver has no queue at all, so the
  isolation case would have had nothing to read. Every queue test fails with one sentence
  naming what to start when Redis is missing, and is never skipped (`AGENTS.md` rule 27).

  **New in the test suite:** `tests/Feature/TenantQueueNameTest.php`,
  `tests/Unit/TenantQueueTest.php`, `tests/Feature/TenantJobTenancyTest.php`,
  `tests/Feature/TenantJobFailsClosedTest.php`, `tests/Feature/TenantIterationTest.php`,
  `tests/Feature/TenantSelectionTest.php`, `tests/Feature/TenantScheduleTest.php`,
  `Tests\Isolation\Cases\QueueIsolationCase`, `Tests\Support\QueuesTenantJobs`,
  `Tests\Support\Jobs\TenantProbeJob`, `Tests\Support\Jobs\CentralProbeJob` and
  `Tests\Support\Console\ProbeForEachTenantCommand`. Every one of them works on tenant
  **rows** with no database behind them, so task T9 adds **no** `ots_t_%_testing` database to
  the test server; the queue is proved against provisioned tenants by the isolation matrix,
  which built its two tenants already.

  **Two corrections to what earlier tasks wrote down.** The task T7 notes and this changelog
  said "a job that opts out of tenancy inherits whatever the previous job left current". From
  the vendor source it does not: `bindOrForgetCurrentTenant()` calls `forgetCurrent()` for
  such a job, and `it('forgets the tenant for a job that opted out of tenancy')` now measures
  it rather than repeating the claim. And `failed_jobs` is written by
  `Illuminate\Queue\Console\WorkCommand`, not by `Job::fail()`, which is why the test harness
  registers the same listener `queue:work` registers.

- **Redis, and the mandatory tenant-migration lock** (task T8). Cache, sessions and queues
  move onto Redis on the app server (decision 0002), and the platform-wide migration lock
  becomes mandatory.

  **The cache follows the tenant.** `OpenTibbStack\Core\Tenancy\SwitchTenantCache` is the
  second switch-tenant task, after the database connection, and it sets the default cache
  store's key prefix from `OpenTibbStack\Core\Tenancy\TenantCachePrefix`: `ots:t:<id>:` while
  a tenant is current, `ots:central:` when none is, never the empty string. The trailing
  colon is load bearing — without it tenant 1's prefix would be a prefix of tenant 12's, and
  anything working on key prefixes would read across. Every `Cache::` call in a tenant
  request is therefore scoped without the caller doing anything, and a default store that
  cannot be prefixed (array, file) throws rather than becoming a silent no-op.
  `Tests\Isolation\Cases\CacheIsolationCase` joins the isolation matrix, so **`cache` moves
  from pending to proved** in `Tests\Isolation\IsolationRegistry`.

  **The lock is mandatory, platform-wide and fail-closed**
  (`OpenTibbStack\Core\Console\MigrationLock`, `HoldsMigrationLock`). Both
  `ots:migrate-tenants` and `ots:migrate-landlord` hold it for their whole run, on two
  separate keys — `<REDIS_PREFIX>ots:lock:migrate-tenants` and `…migrate-landlord` — on a
  cache store of their own (`ots_locks`, Redis, empty prefix), so the key is the same string
  on every app server and does not move when a tenant becomes current. The value is an owner
  token of host, pid and eight random bytes; release and refresh are owner-checked.
  `ots:migrate-tenants` re-checks and refreshes ownership before every tenant and stops
  non-zero if it has lost the lock. **Redis unreachable refuses the run and exits 1**: there
  is no fallback store and no override, because a migration run with no lock is the defect
  this closed. A crashed run unblocks itself when the TTL expires
  (`OTS_MIGRATION_LOCK_TTL`, default 900s, clamped 60–3600s), so there is no force-unlock
  flag; the README carries the literal key and the one-key `DEL` for an operator who cannot
  wait.

  **The session follows the tenant too, through a task of its own.**
  `OpenTibbStack\Core\Tenancy\SwitchTenantSession` sets the same
  `TenantCachePrefix` on the store the session handler holds. It is a second task rather
  than a side effect of the cache one because the handler does **not** share the cache
  store: `SessionManager::createCacheHandler()` clones the cache repository and
  `Illuminate\Cache\Repository::__clone()` clones the store, so the handler keeps its own
  copy. With only the cache task in place that was measured as a leak in both build orders —
  a handler built before any tenant was current kept the prefix it was constructed with, and
  one built while a tenant was current was pinned to that first tenant's prefix; either way
  every later tenant read and wrote the first one's session under the same session id. The
  task therefore sets the prefix on every switch *and* is the thing that builds the handler
  when nothing has yet, so neither order is a bet;
  `skeleton/tests/Feature/TenantCachePrefixTest.php` proves both.
  `Tests\Isolation\Cases\SessionIsolationCase` joins the matrix — writing one fixed session
  id for every tenant, so a shared key space would overwrite rather than isolate — so
  **`session` also moves from pending to proved**, and the Phase 1 acceptance check "A
  request on tenant A's subdomain can never read tenant B's … session" is covered.

  **New in the test suite:** `Tests\Support\RequiresRedis` (a missing Redis fails with one
  sentence naming what to start, and is never skipped — `AGENTS.md` rule 27),
  `Tests\Support\TestRedisKeyspace` (the one guard on deleting a key: environment `testing`
  and a prefix ending in `-testing:`), `Tests\Support\ClearsMigrationLocks` (removes the two
  lock keys by name, so a killed test cannot fail the next fifteen minutes of runs),
  `Tests\Support\ForgetsTestRedisKeys` (called from `Tests\TestCase::tearDown()`, removes
  what a test left under the testing prefix — including the session key Laravel writes on
  every HTTP test), `Tests\Isolation\Cases\CacheIsolationCase`, `SessionIsolationCase`,
  `tests/Feature/MigrationLockTest.php`, `MigrationLockRedisDownTest.php`,
  `RedisRequirementsTest.php`, `tests/Feature/TenantCachePrefixTest.php` and
  `tests/Unit/TenantCachePrefixTest.php`. No test flushes a Redis database or deletes a key
  it did not write, and the new files provision no tenant, so they add no database to the
  test server.

  With the cache and the session proved, three of the five surfaces in MASTERPLAN Phase 1
  deliverable 5 followed a tenant at the end of this task. The queue stayed witnessed as
  unwired until task T9 above; file storage still is (Phase 7).

- **A Redis boot guard** (`OpenTibbStack\Core\Tenancy\RedisRequirements`). Outside `local`
  and `testing` the application refuses to boot unless the cache store, the session driver
  and the queue connection all resolve to the Redis driver and `REDIS_HOST` and
  `REDIS_PREFIX` are set; in every environment it refuses unless the lock store is a Redis
  store with an empty prefix. Same shape and same exemptions as the `OTS_CENTRAL_DOMAIN`
  guard: a `RuntimeException` from `TenancyServiceProvider::boot()`, naming the key and the
  environment variable, with **no exemption for console commands or `package:discover`** — a
  production host needs these values in its real environment before `composer install` runs.

- **`php artisan ots:tenant-orphans`** (`OpenTibbStack\Core\Console\TenantOrphansCommand`,
  task T6a): reports what a failed or interrupted tenant creation left behind, and
  **repairs nothing**. `CreateTenant` leaves a documented state when it fails — the tenant
  row stays `suspended` and is never deleted, the rollback removes the MySQL account and any
  half-migrated tables if it can, and the database is left in place and empty, because
  `DROP DATABASE` is refused on every guarded connection under every bypass purpose (task
  T-A1) and no code path deletes a tenant database (decision 0008). Until now nothing inside
  the application could show an operator that state.

  **Ten findings**, each told from a healthy tenant by what is actually on the server rather
  than by guessing: `placeholder_names` and `name_mismatch` (both unreachable by design, and
  reported precisely because seeing one means an invariant is broken), `suspended_incomplete`
  and `suspended_complete`, `row_without_database`, `row_without_account`, `partial_schema`,
  `empty_database`, `database_without_row` and `account_without_row`. `skeleton/README.md`
  carries the table that maps each one to the creation step that leaves it.

  **`suspended` is ambiguous and the audit log is what resolves it.** A tenant is held
  suspended for the whole of its creation and is also moved there for non-payment (decision
  0008), so a suspended row with nothing missing is either a failure at the `activation` step
  or a correct business decision. The command reads the central log for a
  `tenant.creation_failed` entry at that step and prints `audit: activation`, `audit: none`
  or `audit: unreadable` — evidence, never a claim, because that audit write is itself
  tolerant of failure. `unreadable` covers a missing audit table and a key reference this
  installation cannot resolve, which fails closed (decision 0016). Nothing else from the
  entry is printed; the context column is encrypted data.

  **Report-only, with no audit entry of its own.** No `CREATE`, `DROP`, `GRANT` or `ALTER`;
  no write to `tenants`, no state change, no tenant made current, no tenant account
  authenticated as. `AGENTS.md` rule 18 lists the audited actions and rule 19 adds reads of
  patient data, and this command does none of them, so it writes no entry — the same choice
  `ots:migrate-landlord-status` made, and for the same reason decision 0007 gives about
  audit tables growing quickly. Cleanup is explicitly not part of it: removing a leftover
  means dropping a database, which stays a human job with a proposal behind it.

  **It runs on the `provisioning` connection** (`TenantObjectInventory`, three read-only
  `SELECT`s, every pattern bound and nothing concatenated into any statement). It cannot run
  on the landlord one: `information_schema.schemata` lists only schemas the connected
  account has a privilege on, and in production the landlord credential reaches the landlord
  database alone (decision 0002), so every tenant would be reported as missing.

  **The provisioning credential gains one grant:**
  `GRANT SELECT (User, Host) ON mysql.user`. Two columns, neither of them a secret — not
  `SELECT` on the table, so no password hash is readable through it (`AGENTS.md` rule 12).
  Without it the command **exits 2** and names `--skip-accounts`, which checks the databases
  only and reports the account axis as `not checked`; an unchecked axis is never reported as
  clean. Exit codes are `0` nothing found, `1` something found, `2` could not complete.

  **Only this environment's objects are reported.** A database or account is OTS's only if
  it matches the tenant naming convention for the running environment — `ots_t_<id>`, plus
  the `_testing` suffix in the `testing` environment only — so unrelated databases,
  `mysql`, `sys`, `ots_landlord` and another environment's leftovers are never reported,
  counted or printed. Accounts are matched on the account name and not on the host, because
  a tenant row records no host; a name at several hosts counts as existing, and the host
  count is shown only for `account_without_row`.

  The output names a tenant by `id` and `subdomain`, and a leftover by its database or
  account name — the only identity a leftover with no row has, and both plain by decision
  0015. Every such name is pattern checked on the way out and printed as `(invalid name)`
  otherwise. `name` and `db_password` are not selected at all, and no driver message is ever
  rendered. Nothing new is published: the command, `TenantObjectInventory`, `OrphanReport`
  and `OrphanFinding` are all internal (decision 0014 section 3), there is no new enum or
  exception, and no statement-policy bypass is taken or needed.
- **`php artisan ots:migrate-tenants`** (`OpenTibbStack\Core\Console\MigrateTenantsCommand`,
  task T3a): runs the pending migrations in `database/migrations/tenant/` inside each
  tenant's own database, as that tenant's own MySQL user, through the `TenantMigrations`
  action task T6 shipped. This is decision 0003's "schema changes run once per tenant, so
  migrations must be safe to run across many databases and resumable". Laravel's `migrate`
  is blocked in OTS and spatie's `MigrateTenantAction` is unusable because it calls it. The
  tenant migration folder is still empty: T3a added the command, not a migration.

  **It migrates `active` and `read-only` tenants by default**, with `suspended` and `exited`
  opt-in through `--state` and neither refused. Decision 0008 does not say whether a schema
  change runs in a given state, so the default is a build choice and the reasoning is in
  `skeleton/README.md`: a migration is operator maintenance rather than a request, a tenant
  mid-creation is `suspended` for the whole of `CreateTenant`'s work, and every creation
  that failed from the `CREATE DATABASE` step onward leaves a `suspended` row with an empty
  database and possibly no account. The cost is schema drift on suspended tenants, and a
  resumed tenant has to be migrated before it serves requests.

  **`unreachable` and `failed` are different outcomes, and neither is repaired.**
  `TenantMigrations::assertReachable()` proves a tenant's own account can reach its own
  database — one `hasTable()` through the connection, so the statement policy sees it and
  no raw SQL, PDO handle or banned call is involved — before the migration runs. Without it
  a missing MySQL account and a migration with broken SQL arrive as the same exception type
  and could only be told apart by guessing at a SQLSTATE. No database, account or grant is
  ever created, and no tenant row is changed: the orphan detector (task T6a) reports what a
  failed creation left behind.

  **One tenant failing does not stop the rest** (`--stop-on-failure` is the other
  behaviour), the run exits non-zero if any tenant was `unreachable` or `failed`, and a
  re-run is the recovery because each tenant's own `migrations` table says what it already
  has. The one case a re-run does not fix is a migration that failed halfway: MySQL does
  not roll back DDL, so it runs again against a database that already holds half of it.

  **Audited per tenant, not per run**, as `tenant.migrated` and `tenant.migration_failed`,
  written outside any transaction and after the fact for the reason `AuditLog` gives for the
  tenant side: the schema change is in a tenant database and the audit log is in the
  landlord database, so there is no shared transaction to put them in. A `--pretend` run and
  a tenant with nothing pending are not audited. `writeTolerantly()` is not used — that
  allowlist is `ots:migrate-landlord` alone — so a failed audit write makes the run exit
  non-zero while the remaining tenants still get their turn.

  The output names a tenant by `id` and `subdomain` only: no practice name (decision 0015),
  no database name, no MySQL user and never the driver's message, which carries the
  statement and its bindings (`AGENTS.md` rules 11 and 12). `--isolated` takes a lock on the
  cache store, which is the `file` driver until task T8: it stops a second run on the same
  app server and not one on another app server.

  Iteration is deliberately minimal — ids selected once, each tenant loaded on its own, a
  `forget()` per iteration on top of the one inside `TenantMigrations` — so task T9's
  tenant-iteration helper replaces one private method rather than the command.
  `TenantMigrations::runFor()` gained an optional migrator-options argument for `--pretend`
  and `--step`; it is internal (decision 0014 section 3) and task T6's call site is
  unchanged.
- **Tenant isolation harness** (`skeleton/tests/Isolation/`, driven by
  `skeleton/tests/Feature/Isolation/`): the suite MASTERPLAN Phase 1 deliverable 9 calls
  "the tenant-isolation test suite used by all later phases". Two real tenants, built
  through `OpenTibbStack\Core\Tenancy\CreateTenant`, and one registry that says what has
  been proved about tenant isolation and what has not.

  A later task registers a surface by implementing `Tests\Isolation\IsolationCase` — prepare
  the resource, write a marker, read back what the current tenant sees, read with no tenant
  current — and listing the class in `Tests\Isolation\IsolationRegistry`. The case supplies
  access only. The matrix decides what isolation means and asks the same three questions of
  every surface: the tenant sees its own marker, sees no other tenant's marker, and with no
  tenant current the read is either refused or sees nothing. Failures are aggregated, so one
  run names every broken surface rather than the first.

  **Unwired surfaces are listed with a witness, never skipped.** The cache, the session, the
  queue and file storage do not follow a tenant yet, and decisions 0005 and 0006 name a
  per-tenant encryption key and a per-tenant in-memory search index that arrive in Phase 3.
  Each is a `PendingSurface` carrying an expression that must hold while the surface is
  unwired — no switch-tenant task for it, and the configured store still the shared one —
  and the coverage test asserts it. So a green suite states something measured rather than
  something assumed, and the day a surface is wired its witness goes false, the suite fails
  and the message says to register an isolation case (`AGENTS.md` rule 27: a check is
  replaced by a stronger one, never dropped).

  **No tenant model without an isolation case.** A source scan over the namespaces decision
  0014 fixes for tenant models reports any that is not in the registry. There are no tenant
  models until Phase 2, so the detector is proved against a fixture under
  `tests/Architecture/Fixtures/Isolation/` rather than left to be trusted.

  The two tenants get ids that are decimal prefixes of one another (`N` and `N * 10`), so a
  `GRANT` pattern one wildcard too wide covers the second tenant's database and is caught.
  The credential matrix runs every ordered pair in both directions and also proves each
  account reaches its own database, so a credential that works nowhere cannot pass it
  (MASTERPLAN Phase 1 acceptance check 1, broadened from the single pair task T6 shipped).
  The rows surface is proved over real requests as well, in a sequence through the host gate:
  tenant A's host, the central host, tenant B's host, with nothing reset in between.

  **One defect found and recorded, not fixed: a tenant stays current after its request has
  ended**, within one PHP process. Nothing forgets it — `ResolveTenant` has no terminate
  hook, and spatie forgets the tenant on Octane's `RequestTerminated` event, which this
  skeleton does not install — so a tenant-only route reached afterwards on the central host,
  which holds no tenant and switches nothing, is served with the previous tenant's data.
  Under PHP-FPM, which is how OTS runs (decision 0002), every request gets a fresh process
  and this cannot be reached; it matters for anything serving more than one request per
  process, which today is nothing. A tenant-aware queued job makes its own tenant current
  before it runs, but a job that opts out of tenancy inherits whatever the previous job left
  current. `tests/Feature/Isolation/TenantIsolationHttpTest.php` holds it as a labelled
  tripwire: it asserts the behaviour as measured, so it cannot change unnoticed, and it is to
  be replaced by a test of the correct behaviour when task T9 fixes the lifecycle — never
  relaxed. Task T7 owns the harness, not the request lifecycle.

  **The registered switch-tenant tasks are pinned.** `multitenancy.switch_tenant_tasks` must
  be exactly the list the registry maps to surfaces, so a new switching task fails the suite
  whatever it is called — the name-based witnesses catch the surfaces they are written for,
  and the pin catches everything else.

  `Tests\Support\CreatesTenantDatabases` and `Tests\Support\TenantProbe` are removed. They
  built two tenant databases and two MySQL accounts with hand-written `CREATE USER` and
  `GRANT` statements, because the creation command did not exist when task T5b needed them.
  Every assertion in `tests/Feature/TenantDatabaseSwitchTest.php` moved onto the harness
  unchanged, now against databases, accounts and grants that production code produced. The
  two databases and two accounts that old harness left on a development machine are named in
  `skeleton/README.md` so they can be dropped by hand.

- **Tenant creation** (`php artisan ots:create-tenant <subdomain>`, with the behaviour in
  `OpenTibbStack\Core\Tenancy\CreateTenant`): one command creates a tenant's database, its
  own MySQL user, that user's grants on that one database, the tenant schema and the tenant
  row. The row is inserted **suspended** and flipped to **active** last, only once every
  other step succeeded, so a tenant that exists is either known to work or known to be
  offline. Both state changes share a transaction with their audit entry
  (`tenant.creation_started`, then `tenant.created`); a failure writes
  `tenant.creation_failed` naming the step.

  The database and the MySQL user are both named `ots_t_<id>` from the tenant's own primary
  key (`OpenTibbStack\Core\Tenancy\TenantNames`). Both columns are `NOT NULL UNIQUE` and the
  id does not exist until the insert, so the insert carries a random placeholder in each and
  the update that names them runs in the same landlord transaction — nothing outside it ever
  sees a placeholder. The password is 32 bytes of `random_bytes()` as hexadecimal, stored
  through the `TenantDatabasePassword` cast, shown nowhere and logged nowhere.

  The practice name is **prompted for, never a command-line argument**, because
  `tenants.name` is classified `encrypted` (decision 0015) and an argument reaches the shell
  history and the process list. The command therefore refuses to run with
  `--no-interaction`; automation uses the action class.

  **A failed creation keeps its suspended row, removes what it can (the MySQL user, and any
  tables a half-finished migration left) and leaves the empty database in place.** Nothing in
  OTS may drop a tenant database — `DROP DATABASE` is refused on every guarded connection
  under every bypass purpose (task T-A1) and no code path deletes a tenant database (decision
  0008) — so the orphan detector in task T6a is what reports the leftovers. Because the row
  survives, so does its subdomain: subdomains are never reissued, and a failed attempt from
  the `CREATE DATABASE` step onward spends the name. The error message says so.
- **A tenant's MySQL user reaches its own database and nothing else.** Exactly `SELECT`,
  `INSERT`, `UPDATE`, `DELETE`, `CREATE`, `DROP`, `ALTER`, `INDEX` and `REFERENCES` on its
  own database: no `GRANT OPTION`, no `CREATE USER`, nothing on `*.*`, no `FILE` and no
  stored programs. `tests/Feature/CreateTenantTest.php` creates two tenants and proves each
  user is refused on the other's database (Phase 1 acceptance check 1).
- **A separate `provisioning` connection** (`config/database.php`,
  `OpenTibbStack\Core\Database\ProvisioningConnection`). `CREATE DATABASE`, `CREATE USER` and
  `GRANT` cannot run on the `tenant` connection, which is blank until a tenant exists, and
  must not run as the credential that serves web requests: the provisioning account holds
  `CREATE USER`, which can alter any non-`SUPER` account on the server, and `GRANT OPTION`.
  `DB_PROVISION_*` falls back to the landlord `DB_*` values in the `local` and `testing`
  environments only; anywhere else a missing host, database or username refuses with a
  message naming the variables. Likewise `OTS_TENANT_DB_USER_HOST`, which pins where a
  tenant's MySQL user may connect from and defaults to `%` in local and testing only.
- `OpenTibbStack\Core\Tenancy\TenantMigrations`: runs the tenant migrations inside one
  tenant's database, as that tenant's own MySQL user, and gives up the current tenant
  afterwards. Shared with task T3a, which adds the command that iterates every tenant.
  Spatie's `MigrateTenantAction` is not used: it calls `migrate`, which OTS blocks. Phase 1
  ships no tenant migration, so the run creates the migration repository and nothing else —
  which is also the cheapest proof that the new user can write to its own database.
- `OpenTibbStack\Core\Exceptions\TenantCreationFailed` and
  `OpenTibbStack\Core\Enums\TenantCreationStep` (both published): which step failed, which
  tenant row exists, what the rollback removed, and whether the subdomain can be used again.
  The message names the tenant by `id` and never by `name` (decision 0015), and the driver's
  own reason stays in the previous exception, because a `QueryException` carries the
  statement and one statement on this path carries a credential (`AGENTS.md` rules 11 and
  12).
- **The tenant database connection follows the current tenant**
  (`OpenTibbStack\Core\Tenancy\SwitchTenantDatabase`, now the one entry in
  `multitenancy.switch_tenant_tasks`, with the behaviour in
  `OpenTibbStack\Core\Tenancy\TenantConnection`). Making a tenant current points the
  `tenant` connection at that tenant's own database as that tenant's own MySQL user,
  reading the password through the `TenantDatabasePassword` cast; forgetting it restores
  the fail-closed template verbatim. Spatie's `SwitchTenantDatabaseTask` is not used: it
  sets only the database name, and in OTS each tenant also has its own MySQL user
  (decision 0003), so a shared login would survive the switch.

  All three values are validated before any of them is written, so a refused tenant row
  leaves the configuration untouched rather than half filled with one tenant's database
  and another's credentials. The database name and username must be word characters only,
  within MySQL's 64- and 32-character limits — DSN and SQL safety, because neither is a
  bound parameter; task T6 owns the naming convention and may tighten this, never loosen
  it. The connection is purged rather than reconnected, so the next use re-resolves it and
  the statement policy (task T-A1) is re-attached to it; an unreachable tenant database
  therefore surfaces as a `QueryException` at first use.
- `OpenTibbStack\Core\Exceptions\TenantDatabaseUnusable` (published): the fail-closed
  refusal when a tenant row cannot produce a connection, or when the tenant connection is
  reached while it is still the template. Never a fallback to the landlord connection and
  never to another tenant. Its messages carry the column name and the tenant's `id` only —
  no tenant name (decision 0015), no refused value, no credential (`AGENTS.md` rules 11
  and 12).
- Tenant resolution by subdomain (`OpenTibbStack\Core\Tenancy\SubdomainTenantFinder`,
  now `multitenancy.tenant_finder`). It reads the `Host` header and never
  `X-Forwarded-Host`, so no trusted-proxy setting can change which tenant a request
  reaches; checks the label through the same `ChecksSubdomain` rules the creation
  command will use, so a reserved or malformed label never reaches a query; and looks
  it up once per request on the unique `subdomain` column. A tenant of **any** state
  resolves: what a state permits is enforced by tasks T10 and T11. No caching: Redis
  landed in task T8, which makes a resolution cache possible but does not build one —
  that is a feature with its own invalidation and belongs to whichever task takes it.
- **One host rule for the whole application** (`OpenTibbStack\Core\Tenancy\ResolveTenant`,
  prepended to the global middleware stack): a request is served only on the exact
  central host, or on a host that resolves to a tenant. Everything else — unknown,
  reserved, malformed, several labels below the central domain, outside the central
  domain, no `Host` header — gets the neutral not-found page on every route, in every
  environment, before routing, the session and any cookie. The exact path `/up` is the
  one exemption, so a health check still answers while DNS or the central domain
  setting is wrong.
- `OpenTibbStack\Core\Tenancy\RequireTenant`, registered as the `ots.tenant` middleware
  alias for tenant-only route groups and ordered ahead of `StartSession` in the
  middleware priority list, so a refusal starts no session and sets no cookie.
- The neutral not-found page (`OpenTibbStack\Core\Tenancy\NeutralNotFound`): one
  response for every cause, byte for byte, with no host, no platform name, no tenant
  name, no link and nothing loaded from a third party, in HTML or JSON. An answer that
  differed by cause would let a stranger enumerate the practices on the platform.
- `OpenTibbStack\Core\Exceptions\TenantLookupUnavailable` and a `503` fail-closed page
  for it: a landlord database that cannot be reached is never reported as an address
  that does not exist. Its message carries no part of the host.
- `config/ots.php` with `central_domain`, from `OTS_CENTRAL_DOMAIN`. No default:
  `TenancyServiceProvider` refuses to boot without a usable value, because a platform
  without it answers every request with the not-found page and looks empty rather than
  misconfigured. **Add `OTS_CENTRAL_DOMAIN=ots.test` to `skeleton/.env`.**
- The landlord `tenants` table: `name`, `subdomain`, `database`, `db_username`,
  `db_password`, `state` and timestamps, with every column classified under rule 10.
  `subdomain`, `database` and `db_username` are each unique, because two tenants
  sharing any of them is an isolation break. `state` has no default, so a half-built
  tenant cannot land as `active`. There is no key-reference column yet: the key
  hierarchy is Phase 3, which adds the column in its own migration.
- `OpenTibbStack\Core\Models\Landlord\Tenant`, the model `multitenancy.tenant_model`
  now points at, replacing `Spatie\Multitenancy\Models\Tenant`. Pinned to the landlord
  connection. Only `name` and `subdomain` are mass assignable; the database name, the
  MySQL user, its password and the state are assigned explicitly by the creation
  command (task T6) and the state commands (task T11). `db_password` is hidden from
  every array and JSON form of the model.
- `OpenTibbStack\Core\Enums\TenantState`: `active`, `read-only`, `suspended`,
  `exited` (decision 0008). Cases only — what a state permits is enforced on the
  server by tasks T10 and T11.
- `OpenTibbStack\Core\Casts\TenantDatabasePassword`, which encrypts the tenant's
  MySQL password so a landlord dump yields no tenant database logins. **Interim key:**
  it uses the application encrypter, so the key is `APP_KEY`. Decision 0005 requires a
  master key with one wrapped data key per tenant and a platform key for central data;
  that hierarchy is Phase 3, which re-wraps this column by data migration. Until then,
  rotating `APP_KEY` makes stored tenant passwords unreadable and every tenant
  connection fails closed.
- `TenancyServiceProvider` refuses to boot unless `multitenancy.tenant_model` is the
  OTS model or a subclass of it. Spatie's own model carries no casts, so it would hand
  the switch-tenant task the encrypted password as the password.
- `tenants:artisan` matches a `--tenant` value on `id` and `subdomain`. Every other
  column is a credential, infrastructure, or a status word that would select many
  tenants at once.
- `OpenTibbStack\Core\Contracts\ChecksSubdomain`, the one gate a tenant subdomain
  passes through, bound as a singleton by `TenancyServiceProvider`. The subdomain
  finder (task T5) and the tenant creation command (task T6) both resolve it, so
  resolution and creation cannot disagree about what a legal subdomain is.
  `refusalFor()` reports why a candidate is unusable; `assert()` throws
  `OpenTibbStack\Core\Exceptions\SubdomainRefused` carrying the same reason.
- Subdomain format rules: one DNS label, 1 to 63 characters, lowercase `a-z`,
  `0-9` and the hyphen, no hyphen at either end, no two hyphens in a row, and no
  `xn--` prefix. Refusing the hyphen pair removes the whole reserved-LDH class
  (RFC 5890), and refusing `xn--` stops a tenant registering a punycode
  look-alike of another practice under the shared wildcard certificate. The
  checker never alters its input: uppercase and whitespace are refusals with
  their own reason, not silent fixes, because the stored subdomain is what
  appears in every URL and in the unique index.
- `OpenTibbStack\Core\Enums\SubdomainRefusal`, the nine refusal reasons, each
  with one fixed sentence that never interpolates the candidate. `SubdomainRefused`
  carries that sentence as its message and nothing else; the candidate is
  available only from `sanitizedCandidate()`, with every byte outside `[a-z0-9-]`
  replaced by a question mark and the whole value cut to 67 characters, so no
  markup, control character, forged log line or unbounded host header can travel
  on an exception (`AGENTS.md` rule 11).
- The reserved subdomain list (Phase 1 deliverable 3), approved by Max: platform
  and product hosts, the central sign-in host and the patient-portal host, mail,
  DNS, certificate and RFC 2142 role names, static and asset hosts,
  infrastructure and operations hosts, and the words credential-phishing
  hostnames are built from. It lives in code, in
  `OpenTibbStack\Core\Tenancy\ReservedSubdomains`, so a later phase extends it
  without touching a released migration (`AGENTS.md` rule 23) and no two
  deployments can hold different lists. `demo` and `clinic-two` stay usable: the
  development guide creates them as real tenants.
- Landlord and tenant migration folders, `database/migrations/landlord/` and
  `database/migrations/tenant/`, with `database/migrations/` itself holding none
  (`AGENTS.md` rule 23). An architecture test fails CI if a migration lands there.
- `ots:migrate-landlord`, `ots:migrate-landlord-status`, `ots:migrate-landlord-rollback`
  and `ots:make-migration`. Rollback is refused outside the `local` and `testing`
  environments, with no override flag.
- Laravel's `migrate`, `migrate:install`, `migrate:status`, `migrate:rollback`,
  `migrate:reset`, `migrate:refresh` and `migrate:fresh` are replaced by a command that
  names the OTS replacement and exits non-zero. Each replacement carries the real
  command's own options, so the habitual flags reach the explanation instead of a Symfony
  "option does not exist" error.
- `failed_jobs` as a landlord migration, with every column classified under rule 10.
- `Tests\Support\RefreshesLandlordDatabase`, which builds the landlord schema for a test
  through `ots:migrate-landlord`, since `RefreshDatabase` runs the blocked
  `migrate:fresh`. It refuses to run outside the testing environment or against a
  database whose name does not end in `_testing`.
- `scripts/check-env.ps1` also checks that `ots.test` and `demo.ots.test` resolve to
  `127.0.0.1`, that the Apache or nginx site serving `ots.test` has its web root at
  `skeleton/public` with a `*.ots.test` alias, and that `http://ots.test/` is answered by
  this app. The site file is found by scanning the `sites-enabled` folders, and Apache
  `Define` variables are expanded, so `DocumentRoot "${ROOT}"` is read correctly.

- Monorepo layout: `packages/core`, `packages/ui`, `packages/modules` and the thin
  `skeleton` Laravel 13 application, with the vendor and namespace names fixed by
  decision 0013.
- Core service provider discovery from the skeleton, MySQL-only database
  configuration, and a guard that refuses to run tests against a non-test database.
- Full check command, `cd skeleton && composer check`: Pint, PHPStan, Deptrac and
  Pest, stopping at the first failure.
- PHPStan at level max, with banned-call rules (no cryptographic primitives outside
  the encryption service, no raw SQL concatenation) proven by fixtures.
- Architecture layers, the public model API and the landlord/tenant and module
  boundary rules, enforced by Deptrac and custom PHPStan rules (decision 0014).
- MPL 2.0 `LICENSE` at the repository root and in each package, and the MPL 2.0
  file header enforced on every framework PHP file by Pint's `header_comment` rule
  as a step of the full check command.
- `skeleton/NOTICE`, keeping the MIT notice of `laravel/laravel`, which the
  skeleton is derived from.
- `SECURITY.md` (GitHub private vulnerability reporting, response times, supported
  versions), `CONTRIBUTING.md` and this changelog.
- GitHub Actions CI in `.github/workflows/ci.yml`, on every push and pull request to
  `main`: one job runs the full check command on Ubuntu with PHP 8.4 and a MySQL 8.4
  service, a second job runs `composer audit` and `npm audit --audit-level=high` and
  fails on any finding. Read-only token permissions and every third-party action
  pinned to a full commit SHA.
- `skeleton/package-lock.json`, so the npm audit runs against a pinned dependency tree.
- `.github/dependabot.yml` for the GitHub Actions ecosystem, weekly, so the pinned
  action SHAs get update pull requests.
- Local development guide in `skeleton/README.md`: requirements, database and user names,
  wildcard subdomains on `ots.test` for Windows and Ubuntu, the daily commands and
  troubleshooting. Replaces the stock Laravel skeleton README.
- Root `README.md`: what OTS is, the Phase 0 status, the setup sequence and links to
  `AGENTS.md`, `MASTERPLAN.md`, `CONTRIBUTING.md`, `SECURITY.md` and the decisions.
- `declare(strict_types=1);` enforced by Pint's `declare_strict_types` rule in the new
  `skeleton/pint.json`, as part of the full check command.
- MPL 2.0 header enforced by `skeleton/tests/Architecture/MplHeaderTest.php`, which walks
  `packages/` and `skeleton/tools/` and reads the expected header from `pint-header.json`.

### Fixed

- **Two docblocks claimed a re-authentication would move `ots.factor_at`** (task P2-T17, PR B). It
  does not: it writes a vocabulary of its own, `ots.recent_*`, because that pair answers *which
  factor opened this session* for the Phase 4 dashboard, legitimately holds `recovery`, and carries
  no identity beside it. Corrected in `Identity\SessionLifetime` and on the `session_started_at`
  cast in `Identity\HandoffToken`; the reasons are in `Identity\RecentFactor`.

- **`AccountType`'s docblock described a schema that was never built** (task P2-T2a). It said
  the `account_type` column is a MySQL `ENUM` whose value list fixes each case's position on
  disk, and that `IdentitySchemaShapeTest` asserts that list in order — so reordering the cases
  would silently retype every row. Neither half was true: the column is `varchar(16)`, because
  task T2 built the `ENUM` first and rejected it on a measurement (MySQL gives a NOT NULL
  `ENUM` an implicit default of its first value, so an insert that omitted the column stored
  `platform-admin`), and no test asserts a value list. The warning is replaced by what is
  actually load bearing: the column's 16-character length, which `AccountTypeColumnTest`
  already pins against the longest value the enum names.

- **The Redis boot guard accepted a queue driver the skeleton does not ship** (task T12b).
  `RedisRequirements` required `queue.connections.<default>.driver` to be `redis`, while
  `config/queue.php` ships `ots-redis`, the tenant-scoped `OtsRedisQueue` driver from task T9.
  Outside the `local` and `testing` environments the guard therefore threw on every boot,
  including the `package:discover` that ends `composer install`. The queue is now checked
  against `OtsRedisQueue::DRIVER` and Laravel's own `redis` queue driver is refused, because it
  would put every practice's jobs on one Redis list. `RedisRequirementsTest` builds its
  configuration by loading `config/cache.php`, `config/session.php`, `config/queue.php` and
  `config/database.php`, setting only the five values a production host supplies, so it cannot
  drift from the shipped files again — which is how it missed this.

- **Binding values and connection details no longer travel in exception chains** (task T12b).
  All three connections in `config/database.php` now set Laravel's
  `mask_bindings_in_exception_messages`, so a failing statement's bindings are not substituted
  into the `QueryException` message, the log line or the console. The setting masks bindings
  only — `QueryException::formatConnectionDetails()` appends the host, the port and the
  database name whatever it says — so the two places that attached a caught `QueryException`
  to an exception of their own have stopped: `SubdomainTenantFinder`, where the one binding is
  the subdomain from an untrusted `Host` header and the exception reaches the log on every
  request for the length of an outage, and `CreateTenant`, at the row insert, whose bindings
  are the practice name and the subdomain and whose commonest driver message names the
  colliding subdomain back. Each attaches `OpenTibbStack\Core\Database\DriverDiagnosis`
  instead: the SQLSTATE, accepted only as five uppercase letters or digits, and the driver's
  own error number, which is what tells 1045 from 2002 from 1062. A step after the insert that
  fails in the database — a tenant migration, or the audit write inside the activation
  transaction — is sanitised the same way; the provisioner's own failures are attached
  unchanged, because they already carry the driver's reason without the statement.

- **Six validating patterns accepted a trailing newline** (task T12b). `$` also matches
  immediately before a final newline, so the tenant database and MySQL-user patterns in
  `TenantConnection`, the queue name and lane patterns in `TenantQueue`, the audit action
  pattern in `AuditAction` and the audit subject-type pattern in `AuditLog` each accepted a
  valid value with `\n` appended. All six are now anchored with `\A`, `\z` and the `D`
  modifier, as every other pattern in OTS already was, and each has a test that refuses the
  newline form.

- **The raw-SQL bans covered the facade but not the connection** (task T12b).
  `phpstan-disallowed.neon` banned `DB::raw()`, `DB::statement()`, `DB::unprepared()`,
  `DB::select()`, `DB::insert()`, `DB::update()`, `DB::delete()` and
  `Connection::statement()`/`unprepared()`, which left `Connection::select()`, `selectOne()`,
  `scalar()`, `selectResultSets()`, `selectFromWriteConnection()`, `cursor()`, `insert()`,
  `update()`, `delete()`, `affectingStatement()` and `raw()` — the same methods reached
  through `DB::connection()` — and the query builder's `orWhereRaw()`, `fromRaw()`,
  `groupByRaw()`, `whereIntegerInRaw()`, `whereIntegerNotInRaw()` and `raw()` unbanned. All of
  them are now banned with the existing allowance for `OpenTibbStack\Core\Database` and no
  other, each with a fixture in `tests/StaticAnalysis/Fixtures` that proves it fires and one
  in the allowed path that proves the allowance. No code outside that namespace tripped a new
  ban.

- **`MakeQueueTenantAware`'s docblock overstated what the override buys** (task T12b). It said
  overriding `findTenant()` keeps OTS out of the unserialise path. It keeps the
  `ots.unserialize` identifier out of OTS source; spatie's parent still unserialises the
  payload, and Laravel's worker unserialises the command in any case. The comment now says so,
  and says what the real control is: Redis is reachable from the app server only (decision
  0002), so a payload is never attacker-supplied.

- **`ots:create-tenant`'s refusal no longer names a class App code cannot reach** (task T12).
  The non-interactive refusal ended "Automation uses `OpenTibbStack\Core\Tenancy\CreateTenant`
  instead", which is false for `App\*` code: `CreateTenant` is a core internal and
  `CoreInternal` is unreachable from every `App` layer (decision 0014 section 4), and `Artisan`
  cannot stand in because the command refuses a non-interactive run. The message and the class
  docblock now say who really calls it — core itself and the test suite — and point at the open
  MASTERPLAN item for where the Phase 5 screen runs provisioning.

- **The test suite leaves no MySQL account behind either** (task T12). The account drop read
  the `tenants` rows that survived a test, so an account whose row the test deleted, and an
  account created with no row at all, stayed on the server after a green run.
  `Tests\Support\TestTenantAccounts` is an account registry in the same shape as the task T9b
  database one, dropping through `TenantDatabaseProvisioner::dropAccount()` — the production
  rollback path, so no new statement-policy bypass is involved.

- **A green run no longer prints a teardown give-up line** (task T12). The retry-cap test drove
  `TestTenantDatabases::abandon()` to its limit on purpose, and that wrote to STDERR in every
  run. The destination is now swappable: the cap test captures and asserts the message, every
  other caller still writes to STDERR, and `Tests\TestCase::tearDown()` puts the destination
  back.

### Changed

- **The shared halves of a factor attempt moved out of the two sign-in services** (task P2-T17,
  PR B), so that re-authentication reuses them rather than copying them. `Identity\TotpAttempt` now
  holds the three cost-equalised code comparisons with their dummy secret and the conditional
  `UPDATE` on `last_step`; `Identity\PasskeyAssertion` holds the body size limit, reading the
  submitted credential id, finding that row within one identity, the verification call and the
  signature-counter compare-and-swap with its regression check. A pure move: `VerifyTotp` and
  `VerifyPasskey` keep their own account source, credential-version check, challenge store, audit
  action and pass, and every existing test — including the ones that count hash and HMAC operations
  — passes with no change to its assertions. `VerifyTotp::CODE_LENGTH`, `VerifyTotp::STEP_WINDOW`
  and `VerifyPasskey::MAX_RESPONSE_BYTES` are re-exported from the new classes rather than
  duplicated, so the tests and the documentation that name them on the old classes are unchanged.

- **`Identity\SignInSession::resolveSignedInIdentity()` is public** (task P2-T17, PR B). It tells a
  failed landlord lookup from "nobody is signed in", which re-authentication needs: reading the one
  as the other would answer a correct code with "that code is not correct" because a database was
  unreachable. `SignInSession` is still the only class in OTS that may reach the guard.

- **The default cache store, session driver and queue connection are `redis`** (task T8), in
  `config/cache.php`, `config/session.php`, `config/queue.php`, `.env.example` and
  `phpunit.xml`. The suite now needs a running Redis; the tests that depend on it fail
  rather than skip when it is absent. `phpunit.xml` writes everything under the
  `ots-testing:` Redis prefix, distinct from any prefix a developer's own platform uses, and
  keeps the queue on `sync` because job tenancy is task T9's.
- **`REDIS_CLIENT` defaults to `predis`** instead of `phpredis`. predis is the approved
  dependency and is pure PHP, so no host needs an extension installed to reach Redis. The
  phpredis default would have failed on any host without it, CI included.
- **`REDIS_PREFIX` has no default and is no longer derived from `APP_NAME`.** It is part of
  the platform-wide migration lock key, so deriving it from a value two app servers can set
  differently would have let both of them migrate at once. It is now required outside
  `local` and `testing` by `RedisRequirements`. `config/database.php` no longer imports
  `Illuminate\Support\Str`.
- **`session.connection` defaults to the cache store's Redis connection** (`cache`) instead
  of null, so sessions and cache entries sit in one Redis database rather than sessions
  silently landing in database 0.
- The check that the `tenant` connection is a template with no database and no credentials
  moved from `TenancyServiceProvider::boot()` to `register()`, where it now captures the
  pristine template as well as validating it. Spatie makes the tenant current while the
  service providers boot, so by boot time the live configuration may already hold a
  tenant's own values, and a check against live configuration would report a correctly
  switched connection as a misconfigured one — depending on the order two unrelated
  packages happen to boot in. Every provider registers before any provider boots, so
  registration is the last moment the template is guaranteed to be pristine. The boot-time
  check reads the snapshot, and `forgetCurrent` restores the snapshot verbatim rather than
  blanking three keys.
- The central database connection is named `landlord` instead of `mysql`, in
  `config/database.php`, `phpunit.xml`, the CI workflow and `.env`. The `tenant`
  connection template follows in Phase 1.
- `composer setup` and `post-create-project-cmd` run `ots:migrate-landlord` instead of
  `migrate`, which is now blocked.
- The static-analysis fixtures query a fixture-local Eloquent model,
  `Tests\StaticAnalysis\Fixtures\Support\FixtureRecord`, instead of the stock
  `App\Models\User` that Phase 1 removed.
- The full check command no longer has a Pint `header_comment` step with a hand-maintained
  path list. The header is checked by a test instead, so a new package or module is covered
  the moment its first file lands rather than when someone remembers to extend the list.
  `pint-header.json` stays as the fixer, now invoked on directories.
- `declare(strict_types=1);` added to the 27 files from the stock Laravel skeleton that
  lacked it, 26 by Pint and `skeleton/artisan` by hand, since Pint only sees `.php` files.
  The three stock migrations also picked up Pint's canonical brace formatting.
- `skeleton/.env.example`: `APP_NAME=OpenTibbStack` and `APP_URL=http://ots.test`, matching
  the local development guide.

### Removed

- **`--isolated`, and `Illuminate\Contracts\Console\Isolatable`, from `ots:migrate-tenants`
  and `ots:migrate-landlord`** (task T8). The lock is mandatory now, so a flag asking for it
  means nothing; and Laravel's own mutex took whatever `CACHE_STORE` happened to be and
  falls back to a non-locking path on a store that is not a lock provider, which is a lock
  that fails open. Passing the flag now exits non-zero with "The '--isolated' option does
  not exist." **Upgrade step:** remove `--isolated` from any deployment script; the lock is
  taken either way.
- **The `failover` cache store and the `failover` queue connection**, which fell back to
  `database` and then to `array` / `deferred` — in OTS, to the landlord database and then to
  a per-process cache or a job running inside the dispatching request (`AGENTS.md` rules 7
  and 8). Both are set to `null` rather than deleted, because `cache.stores` and
  `queue.connections` are keys Laravel merges its own default configuration into, so a block
  simply deleted from the skeleton's config file comes straight back from the framework's.
  An explicit null wins the merge and the managers then refuse the name.
- `skeleton/tests/Support/CreatesTenantDatabases.php` and
  `skeleton/tests/Support/TenantProbe.php`, replaced by the isolation harness above. See
  the harness entry under **Added** for what moved where, and `skeleton/README.md` for the
  two databases and two MySQL accounts the old harness left behind on a development machine.
- The stock Laravel `users`, `cache` and `jobs` migrations, `app/Models/User.php` and
  `database/factories/UserFactory.php`. Cache, session and queue data live in Redis
  (decision 0002), so those tables have no place; the central identity schema and its
  model are written in Phase 2, and models belong in the core package under
  `Models\Landlord` or `Models\Tenant` (decision 0014). Keeping a stock placeholder would
  have frozen it: a released migration is never edited (rule 23). `config/auth.php` keeps
  its provider block with no model set, for Phase 2 to fill in.
- Bunny Fonts. The stock Laravel skeleton pulled Instrument Sans from `fonts.bunny.net`,
  which the browser fetched in development and the Vite build fetched at build time, and
  `AGENTS.md` rule 31 forbids assets loaded from third-party CDNs. The `bunny()` entry and
  the fonts helper import are gone from `skeleton/vite.config.js`, the `@fonts` directive is
  gone from `welcome.blade.php`, and the theme in `resources/css/app.css` now names the
  system font stack. No dependency was added or removed.

[Unreleased]: https://github.com/opentibbstack/opentibbstack/commits/main
