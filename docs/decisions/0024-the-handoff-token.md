# 0024 — The handoff token from the central host to a practice

Status: Agreed
Date: 2026-12-27
Affects: 0003, 0004, 0022

Raised by Phase 2 task T10, which ships the second half of deliverable 3. Decision 0004 says
"Sign-in: once on a central domain, then a token hands off to the tenant subdomain" and its rule for
coders says the token is "single-use, short-lived and bound to one user and one tenant". That leaves
four questions a task has to answer before a line can be written: how the token travels, what binds
it to a browser, how a practice-host route declares itself, and where the guard is called.

This file describes **what was built**. Task T10 ships in two pull requests: PR A is the mechanism,
its wiring and its tests, and PR B is the four screens. Everything below is PR A unless it is marked
**(PR B)**.

## Decision

### 1. What a token is, and what a row holds

- **One landlord table, `identity_handoff_token`.** It is central data: it names an identity and a
  tenant, both of which are landlord rows, and it must be readable from a practice host where the
  tenant's own MySQL account cannot see the landlord database at all (decision 0003).
- **30 bytes from `random_bytes()`, hex encoded by `bin2hex()`, 60 characters, 240 bits.**
  Hexadecimal and **not** Base32, which is a change from the plan and is a house-habit choice rather
  than a security one. Base32 exists in OTS for values **a person reads off a screen** — the TOTP
  secret (decision 0020) and a recovery code (decision 0023) — because its alphabet leaves out 0, 1,
  8 and 9. Nobody ever sees a handoff token: it is minted by a server, carried in a form body and
  spent by a server inside a minute. Every machine-only random value in the platform is already
  `bin2hex(random_bytes(n))` — `Console\MigrationLock`'s owner token,
  `Database\TenantDatabaseCredential`'s generated password, `Tenancy\TenantNames`' placeholder — so
  hex is the consistent choice here. It also avoids a **third** copy of the twelve-line Base32
  encoder: `Encryption\Totp`'s is private and cannot be moved (decision 0020 section 2, and the
  isolation registry's witness that `packages/core/src/Encryption` holds nothing but `Totp.php`),
  `Identity\RecoveryCode` already carries a second copy knowingly, and MASTERPLAN records that
  duplication as a debt. `Str::random()` is not used, for decision 0020's reason.
- **The first 20 characters are a plain selector; the last 40 are hashed.** 80 bits and 160 bits.
  The selector finds at most one row; the verifier is what acceptance depends on. The split is what
  makes an attempt cost one hash comparison rather than one per live token. A selector is not a
  credential, because it cannot be presented on its own — the call decision 0021 section 4 made for
  `credential_id` and decision 0023 section 1 made for a recovery code.
- **Unique on `selector` platform-wide**, unlike `identity_recovery_code`'s composite index, because
  the identity is not known before the lookup: the token is the thing that names it. 80 bits make a
  collision a non-event, and a collision is an insert failure answered as the ordinary refusal.
- **The hash is the framework `Hasher`**, bcrypt here, exactly as `identities.password` and
  `identity_recovery_code.code_hash` are. One hasher, one habit. AGENTS.md rule 14 is untouched: the
  facade and the manager are not primitives. The cost is about 150 ms per attempt at the shipped
  rounds, it sits once per entry into a practice rather than on a page load, and the unthrottled-CPU
  path it opens is the same one the TOTP endpoint and the recovery POST already have and task T18
  already owns.
- **Classification (AGENTS.md rule 10):** `selector` plain and justified; `token_hash` plain and
  justified, being a bcrypt digest and never the token; `browser_handle` plain and justified, and a
  **secret while the row is live** (section 3); `credential_version`, `factor_at`, `factor_method`,
  `expires_at`, `used_at`, `identity_id`, `tenant_id`, `id` and the timestamps plain. `factor_at`,
  `factor_method` and `used_at` are nullable and nothing else is. **No `key_ref` column and nothing
  for Phase 3 deliverable 11 to re-wrap**, because nothing on this table goes through
  `OpenTibbStack\Core\Casts\EncryptedText`.
- **No index on `token_hash`, now or later** (AGENTS.md rule 13), and none on `browser_handle`,
  `used_at` or `expires_at`. The migration's docblock is the full classification and points here.
- **The model is `Identity\HandoffToken`, internal**, like `TotpFactor`, `PasskeyFactor` and
  `RecoveryCodeFactor` and for their reason: `Models\Landlord\*` is published API (decision 0014
  section 1) and nothing outside core needs this row. `token_hash` and `browser_handle` are hidden
  from every array and JSON representation; `selector` is not, because it is a handle an operator
  query has to be able to name a row by.

### 2. Sixty seconds, configurable, clamped, and single use decided by the database

- **`ots.handoff_token_ttl`, from `OTS_HANDOFF_TOKEN_TTL`, in seconds. Unset means 60. Clamped to
  15..300**, in the shape `ots.migration_lock_ttl` already has, including the refusal of a value that
  is not a whole number of seconds. 15 at the bottom, because the handoff is four requests across two
  hosts and a slow connection spends seconds on them; 300 at the top, because beyond that the window
  stops being short and the audit entry stops meaning that the person was at the keyboard a moment
  ago. A number outside the range is clamped and not refused, for `MigrationLock`'s reason.
- **One value for the token and the handle.** `Identity\HandoffLifetime` is the one place it is read,
  asked by the row's `expires_at` and by the handle's window. A handle that outlived its token would
  be a secret lying around for no reason; one that died first would make a live token unspendable.
- **Single use is decided by the database.** `UPDATE identity_handoff_token SET used_at = ? WHERE id
  = ? AND used_at IS NULL AND expires_at > ?`, with the affected-row count checked, in one
  transaction with its audit entry. A `SELECT` then an `UPDATE` lets two concurrent POSTs share one
  token. This is the shape `VerifyTotp::accept()`, `VerifyPasskey::advance()` and
  `RecoveryCodes::spend()` already use, and the expiry is in the same statement so a dead token is
  refused by the database rather than by a comparison in PHP.
- **Exactly one `SELECT` and exactly one `check()` per attempt that has a live handle**, whatever the
  answer, compared against `Identity\DummyCredential` when there is no usable row, with every gate
  read after the comparison (decision 0023 section 2). The lookup deliberately does not filter on
  `used_at` or `expires_at`: filtering there would make a dead token answer faster than a live one.
  An attempt with **no** live handle spends nothing at all, and that is deliberate — the answer
  already differs (section 6), so nothing is learned from the cost, and a cheap refusal is what keeps
  an unauthenticated POST cheap.
- **A row is removed by the next issue for the same identity**, in the transaction that is already
  open and under the lock that is already held: `DELETE … WHERE identity_id = ? AND (used_at IS NOT
  NULL OR expires_at <= ?)`. No scheduled command, because there is no scheduler for landlord rows in
  Phase 2 and a token table is not a log. Deleting a row loses no audited fact: both facts worth
  keeping are audit entries, append-only and never pruned. It does cost one question — "was a token
  issued and never used" can no longer be answered from the table once a later issue has swept it,
  and is answered from the audit log instead.

### 3. The token is bound to a handle the practice host minted into its own session

- **New column `browser_handle`: 16 bytes from `random_bytes()`, hex, 32 characters, stored verbatim
  and compared with `hash_equals`.** It is not hashed, so no cryptographic primitive is called and
  decision 0020 section 2 is untouched. Hashing it would protect nothing a reader of a landlord dump
  could not already get around: spending the token also needs the verifier, which is hashed, and the
  practice-host session, which is in Redis under a tenant prefix.
- **It is a secret while the row is live.** Whoever learns a live handle can bind a token of their
  own to the browser that holds it, which is the forced sign-in this binding exists to stop. So it is
  never logged by OTS, never in an exception message, a cache key, a queue payload or a committed
  fixture (AGENTS.md rule 11), and in no URL but the one described under "What is left" below; it is hidden from the model's array and JSON forms alongside the hash,
  and it gets all three protections a short-lived credential gets:
  - **it expires**, on the same clamp as the token, and a stale handle is read as **absent** rather
    than compared and refused, so one answer covers both;
  - **it is replaced on every arrival**, so a browser that starts the handoff twice is bound by its
    second attempt and the handle it was given first stops working at that moment;
  - **it is forgotten on every exchange**, accepted or refused, so nothing stays live after a token
    has been presented against it.
- **The practice host mints it, into its own session, before the token exists.** Only that leg ever
  writes one, always freshly, and it never echoes a handle it was given, so an attacker cannot put
  their handle into somebody else's session. The central host receives it in a query parameter and
  records it on the row.
- **What is left.** The handle travels in one query string, to one central host, so **somebody who
  can read that host's access log live, inside the token's window, holds a usable handle** and could
  bind a token of their own to that browser. Closing that entirely means not passing the handle
  through a URL at all, which needs a fifth leg or a cross-origin read; neither was judged worth it.
  Recorded in MASTERPLAN.
- **What it closes: forced sign-in.** Without it, a link carrying the attacker's token signs the
  victim into the attacker's membership of a practice, and the victim then types patient records into
  a database the attacker reads. Single use and a short life do not touch that attack, because the
  attacker is spending their own token on purpose.
- **What it does not close:** an attacker who controls the victim's practice-host session, who does
  not need a token.
- **Every `ots.handoff_*` session key is declared and read in `Identity\HandoffSession` and nowhere
  else**, pinned by `skeleton/tests/Architecture/GuardCallBoundaryTest.php` in the shape that file
  already pins the pending-session keys to `PendingSecondFactor`. A key read from a raw string is a
  key read without the window that makes the handle safe. The one string under that prefix which is
  not a session key — the configuration key of section 2 — is exempted by its exact spelling and
  pinned to one class by its own scan.

### 4. The token travels in a POST body, and never in a URL or a fragment

- **A POST body.** A query string puts a credential in the practice host's access log, in the
  `Referer` of every sub-resource on the page that answers it, and in browser history. A fragment
  never reaches the server and still survives in history, and would make the handoff depend on
  JavaScript for the part that matters.
- **(PR B) The central host answers the issue leg with a form that posts the token onward**,
  with `Cache-Control: no-store` (decision 0023 section 3's rule for any response carrying a
  credential), `Referrer-Policy: no-referrer`, and **no inline script**: the submit is in
  `public/js/handoff.js`. The page carries an ordinary, **always-visible** Continue button
  rather than one inside `<noscript>`, because `<noscript>` answers only the case where
  scripting is switched off and every other way a script fails — blocked, missing, stale in a
  cache, broken by an extension — would leave the page with no way forward. The token appears
  in exactly one response and is never rendered again.
- **`session.same_site` stays `lax`.** `SameSite` is evaluated on the registrable domain, so a
  central host under the tenant domain space is same-site with every practice host and a Lax cookie
  is sent on the cross-origin POST. Strict would buy nothing the handle does not already buy, and
  would withhold the cookie on every leg in a deployment whose central host sits on a different
  registrable domain. The protection here is the handle, not the cookie attribute.
- **A central host may hand off only when it is the tenant domain space or sits under it.** That is
  `$host === $domain || str_ends_with($host, '.'.$domain)`: two string comparisons, no public suffix
  list. It is deliberately **not** a registrable-domain test, and **it refuses some hosts a browser
  would call same-site** — `auth.example.test` beside `demo.example.test` would work and is refused
  here. Deciding that correctly needs a public suffix list, which is a dependency, a data file that
  goes stale and a new way for the application to refuse to start; the check is conservative in the
  safe direction instead, so every host it permits really is same-site with every practice.
- **`Tenancy\CentralHosts` still accepts a host outside the tenant domain space**, on purpose, for a
  central surface that never hands off. The **handoff** refuses on such a host at the issue leg, with
  the ordinary one-sentence refusal, rather than the platform refusing to boot. The practical cost is
  one deployment shape: a platform that wants its sign-in host beside its practices rather than under
  them has to move it under them. Recorded in MASTERPLAN; no proposal was filed.
- **Every origin is built with the literal `https`**, by `Tenancy\TenantHost`, never from the
  request's scheme — the call decision 0021 section 3 already made for the passkey origin. The
  consequence is stated rather than hidden: the handoff cannot be clicked through over plain http,
  so a developer who wants to try it by hand needs local TLS exactly as the passkey screens do.

### 5. A fourth route declaration, `ots.practice`

- **`OpenTibbStack\Core\Access\PracticeRoute`, alias `ots.practice`, two modes**: bare — a current
  practice, an identity, **and** a membership of that practice — and `guest` — a current practice; an
  identity is optional. One class and two modes rather than two aliases, for `CentralRoute`'s reason:
  the host rule is written once. The mode word is `guest`, the same word that class uses, so there is
  one vocabulary.
- **It exists because none of the other three can carry the exchange.** `ots.public` enforces no host
  rule at all and sits after `SubstituteBindings` in the priority list, which `skeleton/README.md`
  already records as the thing that would reintroduce the 419-versus-404 difference for an
  `ots.public` POST on a practice host; `ots.central` refuses on a practice host by design; `ots.can`
  needs the identity the exchange is about to create. `ots.tenant` has the right host rule and is not
  a declaration, so a route carrying it alone declares nothing and is refused.
- **The practice check is first, always, and whatever the mode.** A practice path asked for on a
  central host, on another practice's host or on a host nobody has heard of answers the neutral
  not-found page.
- **The bare mode asks for a membership and not merely an identity.** A signed-in identity is a
  central fact and says nothing about this practice: a membership can be revoked while a session
  stands, and `AuthenticateSession` is not in the stack. It is deliberately not a permission — a
  landing page or a sign-out control behind one is a page somebody whose role changed cannot reach,
  which turns a role edit into a lockout.
- **No identity, and no membership, are the neutral page and never a redirect.** `RequirePermission`
  settled this and the reason is the host rather than a missing route: a redirect on a practice host
  tells a stranger the subdomain resolves to a practice.
- **An unknown mode admits nobody**, is refused by `Access\RouteDeclarations` and by the check
  command, and is read as neither of the two. `RouteDeclarations` reads the list from
  `PracticeRoute::modes()`, so the vocabulary the middleware enforces and the vocabulary the checker
  validates cannot drift. The declaration vocabulary is now four aliases, pinned in two tests.
- **It sits in the middleware priority list after `CentralRoute` and before
  `PreventRequestForgery`**, for task T9's reason: a 419 on a practice host where an unknown host
  gives a 404 is the oracle the neutral page exists to prevent.

### 6. The exchange POST is exempt from CSRF, and that is safe only because of the handle

- **`validateCsrfTokens(except: ['practice/enter'])` in `bootstrap/app.php`**, beside the ordering
  comment that explains the priority list, and not `->withoutMiddleware()` on the route. The route
  still declares exactly one rule, because `RouteDeclarations` subtracts only declaration aliases
  found in a route's excluded middleware.
- **It has to be exempt.** The form is served by the **central** host, which cannot read the practice
  host's CSRF token and must never be able to: the two sessions are host-only
  (`Tenancy\SessionCookieScope`).
- **The handle is what replaces it, and is stronger.** A CSRF token is a random value in the session
  of the host being posted to; so is the handle, with the addition that the token itself is single
  use, 60 seconds old and bound to one identity and one tenant. Under Lax a cross-site forged POST
  would not carry the practice cookie at all, so it arrives with no handle and is refused before
  anything is read.
- **No 419 is reachable on that path, so there is nothing to tell apart.** Every refusal there is
  `NeutralNotFound::response()`, the status and the body bytes an unknown host answers (the headers
  differ by the session cookies, section 12) — with one exception: a request holding a **live handle** is redirected to the central host it came from, which reveals
  nothing, because holding a live handle already proves the browser did the arrival leg on this host.
- **The answer to a refused exchange depends only on the handle and never on the token.** A token
  that was spent, a token that expired, a token nobody issued and a value that is not a token at all
  are one answer. Telling a dead token from an unknown one would say that the dead one was real.
- **The except-list is pinned to exactly one path** by `skeleton/tests/Architecture/CsrfExemptionTest.php`,
  so the exemption cannot be widened silently. A second entry needs a new decision.
- **No test can see a 419 at all.** `PreventRequestForgery::handle()` returns early on
  `runningUnitTests()`, so the check never fires under the Pest runner, with a token, without one or
  with a wrong one. The exemption and the ordering are therefore read from the configuration rather
  than from a response, which is the division `CentralHostSignInTest` has used since task T9.

### 7. One admission check, asked twice

- **`OpenTibbStack\Core\Identity\HandoffAdmission`, one class, four questions**, asked when the token
  is issued and again when it is exchanged, the second time under a lock on the identity row:
  - **may this row be signed in at all** — `Identity\SignableIdentity`: the account still has a
    password, still holds a confirmed second factor, and is of a type that may sign in
    (`MaySignIn`, the one place that rule lives, decision 0020's rule for coders);
  - **does the membership exist** — `Access\TenantMembership`, the landlord-side half task T7 already
    asks first, before any grant row in a tenant database is read;
  - **does the practice serve requests** — `active` or `read-only`, through
    `Tenancy\TenantWorkStates::permitsRequests()`;
  - **is the credential version unchanged** — `Identity\CredentialVersion::matchesLocked()`, at the
    exchange only, compared under a lock against the number the token row recorded at the issue.
- **`SignableIdentity` is an extraction and not a copy.** The three facts were
  `SignInSession::stillSignable()` from task T14, unchanged and in the same order; the handoff asks
  the same question at a second moment, on a different host, with no pending session in sight, and a
  second copy of three conditions is how two moments start disagreeing about who may sign in.
- **`suspended` and `exited` are refused in the same words**, with no practice name (decision 0015)
  and no indication which of the two it was. A `read-only` practice is entered normally: nothing in
  the handoff writes to a tenant database, so the read-only write gate is never reached.
- **It returns a bool and never a reason.** A reason handed to a caller is a reason a template
  eventually renders.
- **`TenantWorkStates::permitsRequests()` is a new predicate and not a third `match`.**
  `ResolveTenant::refusalForState()` answers the same question in the global host gate and stays as
  it is, because it answers more than a predicate can: it also decides *which* refusal a non-serving
  state gets, the 503 notice page for `suspended` and the neutral page for `exited`. The handoff needs
  the question asked on a **central** host, where no practice is current. The two are pinned equal
  over real requests in `skeleton/tests/Feature/TenantStateMatrixTest.php`.

### 8. The tenant is chosen from input and authorised on the server

- **The request body names a membership id** (`identity_tenant.id`), never a tenant id and never a
  subdomain. The server reads that row and refuses unless its `identity_id` is the signed-in identity
  (AGENTS.md rule 17). There is nothing to enumerate that is not already the requester's own, and the
  tenant is never named by the client at all.
- **Every refusal is one sentence, one status, for every cause**, naming no practice, no subdomain,
  no state and no account. A different sentence per cause is how a stranger learns which practices
  exist and who belongs to them. **(PR B)** the sentence is
  `That practice is not available.`, a constant beside `SignInController::REFUSAL`, rendered in place
  with status 422.
- **(PR B) The account page lists every membership, with no practice state.** A suspended practice and one that has left are listed like any other, and choosing
  one answers the one sentence. A list that marked a practice unavailable would be per-practice
  state readable from a central host, and would be a second answer per cause by another route.
  Each entry shows the practice's name with its subdomain beside it, ordered by name and then by
  subdomain (decision 0025, which replaced "by subdomain and never by `tenants.name`"). The forms
  post an `identity_tenant` id; the practices are eager loaded in one query.
- **The chosen practice travels between the two central legs in the central session**, not in a URL,
  and is forgotten when the token is issued, so a reload mints nothing. A **refused** issue keeps it,
  so somebody whose practice was briefly unreachable can press the button again rather than starting
  over.
- **The practice host sends the browser back to the central host it came from**, not to the canonical
  one: a central session cookie is host-only, so somebody signed in on `ots.test` has no session on
  `auth.ots.test`. The host travels in the query, and
  `Tenancy\HandoffHosts::resolveCentralHost()` is the open-redirect check: a value that is not a
  configured central host, or is one that cannot hand off, becomes the canonical host rather than a
  redirect target. The candidate is normalised the one way the host gate normalises a Host header.

### 9. The lock order, and the one unlocked read

- **The identity row is locked first inside every transaction this task opens**, before anything that
  decides anything is read or written (decision 0023 section 6): one lock order across the whole
  identity path. At the issue that read is also the one that **records** the credential version, so
  the lock and the number come from one statement.
- **The token row is read once, unlocked, before the exchange transaction opens**, because the row is
  what names the identity to lock. That read decides nothing: the conditional `UPDATE` inside the
  transaction is what decides, and its affected-row count is checked.
- **The verifier is hashed before the issue transaction opens**, so no bcrypt runs while a row lock
  is held (decision 0023 section 6).

### 10. `SignInSession` completes the exchange, on a practice host too

- **The guard call and the `Audit\ActingIdentity` call both stay in
  `OpenTibbStack\Core\Identity\SignInSession`** (decision 0022 sections 1 and 3). The exchange adds
  one method there and no second file to either allow-list. `Identity\HandoffTokens` owns rows and
  hashing and **does not name `SignInSession`**; `Identity\HandoffAdmission` does not name
  `HandoffTokens`; `Identity\TenantHandoff` is a third class that owns the order of the legs and
  nothing else. Nothing points back up that chain, so the construction cycle the closure in
  `ActorResolver` exists to prevent is not reintroduced.
- **Inside the exchange transaction, in this order:** the identity row locked, the rest of the
  admission, the spend, then the audit entry pinned to the arriving account and carrying the
  practice. One transaction, so the spend and the entry cannot land apart, and the entry is written
  **before** the guard so that an unwritable landlord leaves nobody signed in.
- **After the commit, in this order:** a session already signed in **as somebody else** on this host
  is ended and audited through `signOut()` — after the commit and never inside it, because that
  sign-out writes its own entry and nesting it in a transaction that might roll back would throw the
  entry away with it; the factor time and method the token carried are planted on this host's session
  through `PendingSecondFactor::adoptFactorPass()`, the only class that may touch the `ots.factor_*`
  keys; the handle is forgotten; and the guard is called, which rotates the session id. A session
  already signed in as the **same** person is left alone: nothing ended, the guard moves it.
- **The session id is not rotated on a refusal.** Rotating before the token is known to be good would
  hand an attacker a cheap way to destroy somebody's practice session by posting nonsense.
- **`identity.handoff_issued` is not pinned to an actor, and must not be.** The person is signed in
  on the central host at that moment, so `Audit\ActorResolver` resolves them from the guard; a pin
  that was not needed is a pin somebody copies to a place where it is wrong. Under the test runner
  that entry carries the `cli` actor, because the resolver checks the console ahead of the guard and
  the whole suite runs with `runningInConsole()` true — a property of the runner and not of the code,
  and the same one MASTERPLAN already records for a queued job's entries. The tests assert the
  **absence** of the pin.
- **Both entries carry `tenant_id`**, which is the first time a Phase 2 identity entry does. So does
  a sign-out on a practice host: without it, the one record of somebody leaving a practice would not
  name the practice. Every caller on a central host, in a console command and in a queued job still
  gets null.
- **`actor_label` is `identity:<id>` and never an address** (decision 0022 section 2). No token, no
  selector, no handle, no subdomain and no practice name reaches any column, including `context`,
  which carries `second_factor` and nothing else.
- **A refused exchange writes no entry** until task T18, for the reason tasks T9, T12, T13 and T14
  each give.
- **The residual is the one decision 0023 section 7 already records for `complete()`**, and it is the
  same window: a reset that commits between the commit here and `Auth::login()` still signs somebody
  in. Closing it means holding a landlord transaction open across a session write or re-checking
  after the guard, which is re-authentication — task T17's, as it is there.
- **(PR B) The central host is written back after an exchange that signed somebody else out.**
  `completeFromHandoff()` ends a session already signed in as a different person, and
  `invalidate()` takes `ots.handoff_central` with it — so the browser that has just entered
  would hold no record of where it came from, and the sign-out control on the practice page
  would send it to the canonical central host rather than to the one it holds a session on.
  `TenantHandoff::enter()` therefore calls `HandoffSession::rememberCentralHost()` after a
  successful exchange, with the host it resolved **before** the exchange and never with
  anything that arrived on that request. It is the only write of that key outside leg 2.

### 11. (PR B) Leaving a practice is a fifth method and not a fifth leg

- **`HandsOffToTenant::leave(): string`.** One method added to the contract on 2026-12-27,
  with Max's approval, while the contract is unreleased and nothing outside core implements
  it. It ends the practice host's session, audits it, and answers the central origin to send
  the browser back to.
- **It is on this contract and not on `VerifiesCredentials`**, because what makes it different
  from an ordinary sign-out is a fact only the handoff holds — which central host this browser
  came from — and that fact has to be read before the session that holds it is ended.
- **The order is the whole method:** resolve the central host through
  `HandoffHosts::resolveCentralHost()`, then `SignInSession::signOut()`, then answer the
  origin. `signOut()` invalidates the whole session store, so a sign-out that read the host
  afterwards would always answer the canonical one, and a browser signed in on `ots.test`
  holds no session on `auth.ots.test`.
- **It never refuses and never answers null.** There is always a central host to go back to,
  and whether a session existed is not a stranger's business — `signOut()`'s rule since task
  T14.
- **It ends one session on one host.** Somebody who has entered three practices holds four
  sessions; ending the others needs a session index and is task T17's.
- **`HandoffSession::endHandoff()` was removed with this.** Ending the session invalidates the
  store, which takes every `ots.handoff_*` key with it, so a second way to forget them was a
  second way to be wrong about which of the two had run.

### 12. (PR B) A refused exchange is the neutral page, and carries the session cookies

- **The application layer may not name `Tenancy\NeutralNotFound`** (decision 0014 section 4),
  so `App\Exceptions\HandoffRefused` is thrown by the controller and `bootstrap/app.php` —
  already on `RoutesConfigCoreInternalTest`'s reviewed list for that class — renders it through
  the same `NeutralNotFound::response()` call the host gate makes. Status and body bytes are
  identical by construction rather than by a copy kept in step.
- **The headers differ by `Set-Cookie`, and that is accepted.** This refusal happens inside the
  routed request, after `StartSession`, so the response also carries the session cookie and the
  XSRF cookie; an unknown host is refused by the global gate before any session exists and
  carries neither. The cookies are **not** stripped: a response that dropped them would be a
  second code path whose only job is keeping two answers in step, and what the difference tells
  a stranger is that a session was started here — which `GET /` (declared `ots.public`) and
  `GET /practice/enter` already say out loud on every practice host, each by answering at all.
  `skeleton/tests/Feature/Identity/HandoffNeutralBytesTest.php` asserts the status, the body
  and every other header equal, and states the difference.
- **No `Referrer-Policy` on the neutral page**, where all four legs send `no-referrer`: that
  page carries neither a handle nor a token, and a header one host sent and another did not
  would be the oracle the page exists to prevent.
- **`HandoffRefused` is registered as not reported.** The exchange is an unauthenticated POST
  exempt from the CSRF check, so anybody can produce it as fast as they can send requests, and
  a reported exception is a log a stranger can fill. It carries no token, selector, handle,
  identity, tenant or previous exception, and its message is a constant. Task T18 owns the
  record of a refused attempt and the rate limit that bounds it.

## Why

### Why a handle rather than no binding

Single use and sixty seconds answer replay. They do not answer the attack that matters on a platform
holding medical records: a link that signs somebody into somebody else's practice, after which that
person's work lands in a database the attacker reads. Binding is the only thing that answers it, and
binding needs the receiving host to have put something in the browser **before** the token exists.
That is two extra redirects, which is the whole cost.

### Why the handle is not hashed

Because the comparison has to be one `hash_equals` against a value held in a session, and hashing it
would protect nothing a reader of a landlord dump could not already get around: spending the token
also needs the verifier, which is hashed, and the practice-host session, which is in Redis under a
tenant prefix. Hashing it would mean either a second bcrypt on the request path or a `hash()` call,
and the second of those widens decision 0020 section 2's primitive boundary for nothing. It is still
a secret, and section 3 says what that costs it.

### Why bcrypt for the verifier, when 160 random bits need no stretching

One credential-comparison idiom in one codebase, which is decision 0023's argument and still the
right one. A SHA-256 digest compared with `hash_equals` would be the better fit on the merits — the
verifier is machine-generated, never typed, never reused and dead in a minute — and is not taken,
because buying 150 ms by widening the primitive boundary is a bad trade. The lever if that ever stops
being true is the rate limit, which is task T18's.

### Why hexadecimal, when the other two credentials are Base32

Section 1 gives it: Base32 is for values a person reads, a handoff token is read by nobody, every
machine-only random value in OTS is already hex, and a third copy of the Base32 encoder would have
added to a duplication MASTERPLAN already records as a debt.

### Why a fourth declaration and not `ots.public` plus `ots.tenant`

`ots.public` enforces nothing, including no host rule, so the exchange would answer on every host;
and it sits after `SubstituteBindings` in the priority list, which `skeleton/README.md` already
records as the thing that would reintroduce the 419-versus-404 difference for an `ots.public` POST on
a practice host. `ots.tenant` has the right host rule and is not a declaration, so a route carrying it
alone declares nothing and is refused. A fourth declaration is the smallest honest answer, and it is
the mirror of one that already exists.

### Why the practice landing page declares no permission

A landing page behind a permission is a landing page somebody whose role changed cannot reach, which
turns a role edit into a lockout. Permissions guard what touches tenant data. Being in a practice is
what the membership decided, which is why the bare mode checks the membership instead.

## Rules for coders

- Generate a token and a handle with `random_bytes()`, never with `Str::random()`.
- Compare a verifier through the framework `Hasher`, exactly once per attempt, against
  `Identity\DummyCredential` when there is no usable row, and read every gate after the comparison.
- Compare a handle with `hash_equals` and never hash it. Do not add a digest to this table.
- Treat a handle as a secret for as long as the row is live: never log it, never put it in an
  exception message, a cache key, a queue payload or a committed fixture, and never leave one in a
  session after a token has been presented against it.
- Spell an `ots.handoff_*` session key in `Identity\HandoffSession` and nowhere else, and read the
  factor marks through `Identity\PendingSecondFactor`.
- Spend a token with a conditional `UPDATE` whose affected-row count is checked, in the same
  transaction as its audit entry, with the expiry in the same statement.
- Never put a token or a selector in a URL, a log line, an exception message, a cache key, a queue
  payload or a committed fixture. Identify a row by `id` and an account by `identity_id`.
- Issue a token only from a session the guard holds, for a membership row whose `identity_id` is that
  identity, and never for a tenant named in the request.
- Ask `Identity\HandoffAdmission` at the issue and again at the exchange, the second time under a
  lock on the identity row. Do not add a second copy of any of its four questions, and do not ask
  `SignableIdentity`'s three anywhere but through it.
- Call the guard and `Audit\ActingIdentity` from `Identity\SignInSession` and nowhere else. Do not
  pin an actor for a write made while the person is signed in.
- Build a practice or central origin with `Tenancy\TenantHost`. Never take the scheme from a request.
- Keep `session.same_site` at `lax` and `session.domain` unset. If a deployment needs a central host
  on another registrable domain, the handoff refuses there; do not fix it by widening the cookie.
- Keep the CSRF except-list at exactly one path. A second entry needs a new decision.
- Do not widen the token length, the alphabet, the TTL clamp or the number of legs without a new
  decision.
- Read the central host before ending a session, never after: `signOut()` invalidates the
  store. Write it back with `HandoffSession::rememberCentralHost()` after an exchange that
  ended somebody else's session, from the value resolved before the exchange.
- Answer a refused exchange with `App\Exceptions\HandoffRefused` and never by building a
  not-found response in the application layer. Keep it unreported and keep it empty.
- Do not put a control the handoff depends on inside `<noscript>`.

## Consequences

- Entering a practice is four HTTP requests across two hosts. A reader of the access logs sees a
  pattern; a person sees one click.
- The handoff cannot work from a central host outside the tenant domain space, and cannot be
  exercised over plain http at all.
- One bcrypt per attempt on an unthrottled route is a CPU path task T18 has to bound, beside the ones
  it already has.
- A person now holds one session per host. Signing out of one leaves the others, which makes task T17
  larger: it needs a session index keyed by identity.
- `landlord_audit` gains two actions and, for the first time in the identity path, rows with a
  `tenant_id`. The Phase 4 audit viewer lists them as a pair, because an issue with no exchange is a
  thing worth seeing.
- The declaration vocabulary is four aliases. Every later task that registers a route on a practice
  host uses this one or `ots.can`.
- `SignInSession`'s constructor changed, and three of its collaborators moved behind
  `Identity\SignableIdentity`. Nothing outside core constructs it.

## History

- 2026-12-27 — Raised and drafted by Phase 2 task T10, PR A. Decision 0004's "a token hands off to
  the tenant subdomain" is what this file makes buildable; nothing in 0004 is reinterpreted. The
  planned Base32 encoding became hexadecimal before the first line was written (section 1), and no
  proposal was filed for the central-host limit — it is section 4 and a MASTERPLAN row.
- 2026-12-27 — PR B: the six routes and the four pages. One contract method, `leave()`, added
  with Max's approval while the contract is unreleased (section 11); the central host written
  back after an exchange that signed somebody else out (section 10); the neutral-page cookie
  difference accepted and recorded (section 12). `HandoffHosts::canonicalPermits()` and
  `HandoffSession::endHandoff()` removed, both dead.
- 2026-12-27 — Task T11: the account page shows practice names (decision 0025). One bullet of
  section 8 changed, and nothing else.
