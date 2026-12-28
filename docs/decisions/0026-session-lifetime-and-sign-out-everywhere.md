# 0026 — Session lifetime, the credential stamp and sign-out everywhere

Status: Agreed
Date: 2026-12-27
Affects: 0022 (Consequences), 0023 (section 7), 0024 (sections 5 and 10)

Raised by Phase 2 task T17, session security (MASTERPLAN Phase 2 deliverable 13). Decision 0022
closes with "Nothing can end a session that is already signed in: Phase 2 has no session index, no
sign-out-everywhere and no AuthenticateSession in the stack. Deliverable 13 (task T17) owes all
three." This file answers what replaces all three, and how long a session lives.

Task T17 ships in two pull requests. This file describes **PR A**: the timeouts, the stamp,
sign-out everywhere and the cookie rules. PR B, re-authentication for a sensitive action, is not
approved and gets its own plan and its own section here when it is.

## Decision

### 1. A session carries three stamps, and `Identity\SessionLifetime` is the only class that may spell them

- `ots.session_started_at` — when the **central** sign-in happened. Written once and never
  rewritten.
- `ots.session_seen_at` — the last request that counted as activity.
- `ots.session_version` — `identities.credential_version` as it stood when the sign-in was
  audited.
- The literals are pinned to that one class by `GuardCallBoundaryTest`'s sweep, beside
  `ots.pending_*`, `ots.second_factor*`, `ots.factor_*`, `ots.passkey_challenge*` and
  `ots.handoff_*`. The two **configuration** keys under the same prefix,
  `ots.session_idle_minutes` and `ots.session_absolute_hours`, are excluded from that sweep by
  their exact spelling and pinned to `Identity\SessionDeadlines` by a second one — the technique
  `ots.handoff_token_ttl` already uses, so that a session key added to `SessionDeadlines` would
  still fail the first scan.
- `ots.factor_at` and `ots.factor_method` keep their meaning from decision 0022 and are not
  renamed. They answer "which factor opened this session"; these three answer "may this session
  still act".

### 2. The version is the number read under the lock, and that narrows the decision 0023 section 7 window

- `SignInSession::audited()` compares the version under `FOR UPDATE` inside the transaction that
  writes `identity.signed_in`, and now **returns** that number through
  `CredentialVersion::pendingVersionLocked()`. The session is stamped with it, never with a later
  read and never with the value on a row loaded earlier in the request.
- A reset that commits between the audit commit and `Auth::login()` therefore signs somebody in
  whose stamp is already stale, and the next request on any host ends that session. The window
  stops being open-ended and becomes one response wide. It is **not** closed to zero, and this
  file says so rather than claiming otherwise: closing it entirely means holding a landlord
  transaction open across a session write, which decision 0023 section 7 already weighed and
  rejected.

### 3. Raising `identities.credential_version` ends every session on every host, and there is no session index

- The stamp is compared on every request against the identity row the guard loads anyway, so the
  comparison costs no query on any route that already reads the user.
- Raising the number is therefore sign-out everywhere, and it is also what makes
  `ots:set-identity-password` and `ots:reset-identity-factors` reach a session that is already
  signed in — which neither command could do before this task. Neither command changes.
- It also ends pending sign-ins and refuses unspent handoff tokens, because `CredentialVersion`
  and `HandoffAdmission` already compare the same column. That is correct and deliberate: a
  half-finished sign-in holding a verified password, and a minted token nobody has spent, are
  exactly what somebody pressing that button means to revoke.
- **What is given up, stated plainly.** There is no device list, no "sign out my other session
  but keep this one", and no answer to "where am I signed in?". Each needs a landlord row per
  session, written on every request on every host, with its own retention and its own sweeper,
  and no Phase 2 deliverable asks for any of the three. MASTERPLAN's "which means a session
  index" is superseded by this section, which Max decided on 2026-12-27.
- **What a local sign-out leaves.** `Session\Store::save()` writes with no dirty check, so a request
  that was already running when a session ended can write that session back under its old id. After
  a central sign-out the number has moved, so the gate refuses it. "Leave this practice" moves no
  number, so there the old id works again until its own deadlines. The browser no longer holds that
  id, so only somebody who had copied the cookie could use it, and a central sign-out ends it.

### 4. Where the browser goes when its session has just ended

- A **stranger** on a practice host gets the neutral not-found page, unchanged, byte for byte.
  Decision 0024 section 5 is untouched for every state it describes.
- A browser whose **own valid signed-in session** has just ended there is redirected to the
  central host it came from, with one plain sentence and no practice name, no subdomain, no
  identity and no cause. This is a state decision 0024 section 5 does not describe: that sentence
  is about a declaration meeting no identity, and this browser had one here.
- It reveals nothing. Reaching this state requires having spent a single-use token bound to a
  handle this host minted, inside 60 seconds, against a membership the server authorised.
  Decision 0024 section 12 already accepts that a practice host's refusals carry session cookies
  an unknown host does not, and records that `GET /` and `GET /practice/enter` already answer on
  every practice host.
- The central host is read from `HandoffSession` **before** the session is ended, for the reason
  decision 0024 section 11 gives for `leave()`: ending it takes `ots.handoff_central` with it.

- One static page, `GET /session-ended`, declared `ots.central:guest`, holding one sentence —
  "Your session has ended. Please sign in again." — and a Continue link to `/account`.
- It exists because a sentence cannot be flashed across hosts: the practice host's session is the
  one being thrown away, and the central host's is a different session on a different cookie. And
  neither existing page is right for both cases — `/account` needs an identity that has just gone,
  and `/sign-in` with no explanation leaves somebody wondering what happened to their work.
- **Nothing is carried in the URL**: no cause, no practice, no next step. Decision 0022's rule for
  the sign-in redirect, kept.
- **303**, not 302, so a browser follows a timed-out POST with a GET. A request that expects JSON
  gets **401** with the same sentence instead.
- The sentence appears twice, in the Blade and in `SessionEnded::MESSAGE`, because the application
  layer may not name a core internal (decision 0014 section 4) and the sentence is not on a
  published contract. `tests/Feature/Identity/SessionEndedPageTest.php` fails if the page stops
  containing the constant.
- The Continue link is a relative URL, so it stays on the central host the request arrived on.

### 5. One gate, every route, before anything reads the user, and a dead session is always ended

- `Identity\EnforceSessionLifetime`, alias `ots.session`, in the `web` group and pinned in the
  middleware priority list immediately after `ShareErrorsFromSession` and immediately before
  `Access\CentralRoute`.
- It is not an access declaration: `Access\RouteDeclarations` counts four aliases and this is not
  one, so a route carrying it still declares exactly one rule. The pattern is
  `Identity\RequirePasskeys`', with one difference — that alias is deliberately left out of the
  priority list, and this one must be in it, because the list is what Laravel sorts a route's
  middleware by.
- Before the three refusing declarations, because all three read the authenticated user; and
  before `PreventRequestForgery`, because a 419 a dead session could reach on a practice host,
  where an unknown host gives a 404, is the oracle `Tenancy\NeutralNotFound` exists to prevent
  (task T9's rule).
- It reads the user with `$request->user()`, which decision 0022 section 1 states is not a guard
  call. It ends a session through `Identity\SignInSession`, which is the one class that may.
  Neither allow-list grows.
- `tests/Architecture/SessionGateCoverageTest.php` fails the check command if any registered route
  but `/up` stops running it. `/up` is registered outside the `web` group and starts no session.
- Livewire (Phase 5) needs no second hook: its update endpoint is a web route.

- The gate **always** ends and audits a dead session, whatever route it arrived on.
- A route whose declaration admits somebody with no identity — `ots.public`,
  `ots.central:guest`, `ots.central:pending`, `ots.practice:guest` — then **carries on as a
  stranger**. Without this, a stored practice session from yesterday would interrupt
  `GET /practice/enter` and the handoff would fail every morning.
- Any other route is answered by `Identity\SessionEnded`.
- Which routes admit a stranger is read from the declaration through
  `RouteDeclarations::admitsWithoutIdentity()`, never from a list of paths, so a route added later
  is covered by the rule rather than by somebody remembering it. A route with no declaration, with
  two, or with a mode this code does not know admits nobody.
- After an end, nothing later in the request may see the user. `Auth::logout()` sets that, and the
  gate also replaces the request's user resolver, so a `Logout` listener that threw cannot leave a
  resolved user behind for `PracticeRoute` to admit.

### 6. Laravel's `AuthenticateSession` is not used, and this file records why

- It takes a guard contract in its constructor and calls `logoutCurrentDevice()`, so adding it
  breaks decision 0022 section 1 — which `GuardCallBoundaryTest` enforces and which "is never
  relaxed with an allow-list entry".
- And it would not do the job. It returns early when the account's password hash is null, and
  `ots:reset-identity-factors` nulls the password — so the one command this task exists to make
  retroactive is the one that middleware waves through. It also sees a password change and nothing
  else: no factor reset, and no person pressing a button.

### 7. Two deadlines, configurable with limits, refused and not clamped, and the store that must outlive them

- Idle: `OTS_SESSION_IDLE_MINUTES`, default **60**, limits **5 to 120**.
- Absolute: `OTS_SESSION_ABSOLUTE_HOURS`, default **12**, limits **1 to 24**, measured from the
  central sign-in and carried to a practice on the handoff token row.
- A value outside the limits, a value that is not a whole number, and an absolute limit shorter
  than the idle one are each a **boot refusal** naming the variable and the limits.
  `Identity\HandoffLifetime` clamps; these do not, because they decide how long a session holding
  access to medical records stays usable and a platform that quietly served two hours where an
  operator wrote ten is a platform whose security setting is whatever the code felt like.
- **The clock is per host.** An hour of work inside one practice does not keep the central session
  alive, and does not keep another practice's session alive either: each is reached by its own
  requests, and a session nobody sends a request to is a session nobody is using. Accepted by Max
  on 2026-12-27.
- **Nothing may move `ots.session_started_at`.** Entering a practice adopts the central session's
  value from the token row rather than starting a second clock, or somebody who enters a practice
  every eleven hours would stay signed in for ever.

- Measured in Laravel 13.46.0, not assumed: `session.lifetime` is the Redis TTL
  (`CacheBasedSessionHandler::write()` puts with `$minutes * 60`, with `$minutes` taken from it by
  `SessionManager::createCacheHandler()`) and the cookie expiry
  (`StartSession::addCookieToResponse()`). Both are re-armed on every request, because
  `Store::save()` writes with no dirty check. On its own it is a sliding window and nothing more.
- Shipped as **1440** (one day). It must outlive the idle limit and boot refuses when it does not:
  the store would otherwise drop the session before the idle rule could end it, the end would be
  silent and unaudited, and a practice host would answer the neutral not-found page where it
  should be sending the person back with one sentence. One day is chosen so that somebody
  returning the next morning is told their session ended.
- The **absolute** limit needs no relation to it, because the TTL slides.

### 8. Four causes, one answer

| Cause | What happened |
| --- | --- |
| `unstamped` | The session cannot say when it began or what it was opened against. |
| `credential_version` | The number no longer matches the identity row. |
| `absolute` | More than the absolute limit since the central sign-in. |
| `idle` | No request that counted as activity for longer than the idle limit. |

- They are asked in that order, and the order is the order a cause is **reported** in. A
  credential change is asked before either deadline because it is a fact about the account rather
  than about this session: a session that is both revoked and idle has to be recorded as revoked,
  or the one entry proving that an operator's reset reached a signed-in session would read as
  somebody wandering off for an hour. The absolute deadline is asked before the idle one for the
  narrower version of the same reason.
- A missing stamp is refused: fail closed, one answer for every cause — `CredentialVersion`'s
  rule, applied to a signed-in session. Every session signed in before this release ends on its
  next request, which is one re-typed sign-in per deployment, the cost decision 0023 section 7
  already accepted for the pending window.
- The person is told the same sentence whichever it was.

### 9. Polling is a fact about a route, and nothing is built for it yet

- When the first polling surface arrives, the **route** says that it polls, and such a request is
  checked against both deadlines but does not count as activity.
- No header ever decides it. `Request::ajax()`, `prefetch()` and `isPrecognitive()` each read a
  header a client sets, and a session's life may not depend on a claim the client makes.
- Nothing in Phase 2 polls, so no marker is built. MASTERPLAN carries it to Phase 5.

### 10. The cookie travels over HTTPS and stays same-site; the payload stays unencrypted

- `session.secure` must be true outside `local` and `testing` — the exemption list
  `Tenancy\RedisRequirements` already defines, so local http development is unchanged. This is the
  rule `Tenancy\SessionCookieScope`'s docblock hands to deliverable 13 by name.
- `session.same_site` must be `lax`, in **every** environment. `strict` drops the cookie on the
  handoff's cross-host POST and breaks entering a practice; `none` sends it on any cross-site POST,
  and that POST is the one path in OTS exempt from the CSRF check (decision 0024 section 6). A rule
  that only applied in production would be a rule nobody meets until deployment day.
- **`session.encrypt` stays false.** `APP_KEY` and Redis are both on the app server (decision
  0002), so encrypting the payload protects nothing against a compromised database server — no
  session byte is there — and costs a cipher operation per request on every host. What keeps the
  session harmless is a rule rather than a cipher: **nothing personal goes in the session**. It
  holds an identity id, three timestamps, a factor slug and a handoff tenant id. A later task that
  wants to put a name, an address or anything clinical there revisits this section in the same
  breath.

### 11. Signing out is one control, and it ends everything

- `POST /sign-out` on the central account page, with an ordinary CSRF token. There is **no**
  separate "sign out everywhere" button and no second route: two controls, one of which leaves
  three practices open, is a choice nobody wants to have to get right while handing a shared
  machine over. The button says what it does underneath it: "This signs you out of every practice,
  on every device."
- `Contracts\VerifiesCredentials::signOutEverywhere()` is the published method. `signOut()` is
  unchanged and still ends one session: it is what a new sign-in attempt,
  `HandsOffToTenant::leave()` and an exchange that finds somebody else signed in each call.
- **The version is raised only for a session that is signed in**, and only when that session's
  stamp still matches the row. A pending session must never raise it: somebody who knows only the
  password could otherwise sign the owner out of every practice and every device, which turns a
  stolen password into a denial of service against the person whose account it is. A session whose
  stamp is already behind has nothing left of its account's to end. Both end locally.
- **The asking session always ends**, whatever happened to the rest, including a landlord database
  that cannot be reached at all — a sign-out that left a
  verified session standing because a database was unreachable is task T14's one forbidden
  outcome. When the revocation failed, the person is told in one sentence that never says why:
  "You are signed out here. Other sessions may still be open."
- `POST /sign-out` is the one route the gate does not answer on, by **route name**: somebody whose
  central session went idle and who presses "Sign out" must still end their practice sessions, and
  the gate would otherwise have thrown the session away before the controller could raise the
  version.
- It is deliberately **not** behind a recent factor. It is a safety action, and somebody who
  believes a stranger holds their account must be able to press it at once.

### 12. Audit

| Event | Action | Actor | `tenant_id` | Context |
| --- | --- | --- | --- | --- |
| Idle end | `identity.session_ended` | the account, pinned | the practice, or null | `cause: idle` |
| Absolute end | `identity.session_ended` | the account, pinned | the practice, or null | `cause: absolute` |
| Version mismatch | `identity.session_ended` | the account, pinned | the practice, or null | `cause: credential_version` |
| Missing stamp | `identity.session_ended` | the account, pinned | the practice, or null | `cause: unstamped` |
| Sign-out everywhere | `identity.sessions_revoked` | from the guard, not pinned | null | none |

- One action with four causes, not four actions: it is one fact — the platform ended this session
  rather than the person — reached four ways. `identity.signed_out` keeps its meaning, and a
  central sign-out writes both, in that order: the revocation inside the transaction that raises
  the number, then the local end.
- An end is audited **after** the session is gone, which is `signOut()`'s order and reason;
  nothing is signed in at that instant, so the actor is pinned through `Audit\ActingIdentity` by
  `Identity\SignInSession`, the one class that may call it.
- The revocation is audited **before** the raise, inside the same transaction, so a landlord that
  cannot be written leaves every session standing rather than revoking them with no record. It is
  not pinned: the person is still signed in, so `Audit\ActorResolver` resolves them from the guard,
  and a pin that was not needed is a pin somebody copies to a place where it is wrong (decision
  0024 section 10). Under the test runner that entry carries the `cli` actor, for the reason
  `identity.handoff_issued` already does.
- No version number, no deadline, no stamp value and nothing about a credential reaches any
  column. The four causes are constants.
- **A session nobody returns to writes nothing.** An idle or absolute end is noticed on the next
  request; with no next request Redis expires the key and nothing runs. The log answers "this
  session was ended by the platform", never "every session that ever lapsed". Writing the second
  would need a sweeper on every host holding a lock over Redis, which no deliverable asks for and
  AGENTS.md rule 18 does not require.
- **Two requests meeting the same expired session write two entries.** Nothing deduplicates them,
  and deduplicating would need that same lock.

## Why

### Why a counter and not a session table

The question deliverable 13 asks is "end every session this person holds". A counter answers it in
one integer, on the row the credential is on, read by primary key in the statement that already
locks it — which is decision 0023's own reason for putting the version there rather than in a
session table, quoted one task later. A session table answers three further questions nobody has
asked yet, at the price of a landlord write on every request on every host.

### Why absolute time is measured from the central sign-in

Because the alternative lets somebody stay signed in for ever by entering a practice every eleven
hours. The handoff already carries `factor_at` and `factor_method` across hosts on the token row,
so carrying the origin of the session is a third value on a path that exists.

### Why a token with no origin is refused rather than signed in

Signing somebody in and ending them on their next request would spend a single-use token for a
session that never worked. The refusal is before the transaction that spends it.

## Rules for coders

- Read and write `ots.session_*` only through `Identity\SessionLifetime`.
- Stamp a session with the version read **under the lock** inside the transaction that audits the
  sign-in. Never a later read, and never a value off a row loaded earlier in the request.
- End a session through `Identity\SignInSession`. Do not add a second class that ends one, and
  never reach the guard to do it.
- A refusal on a practice host is the neutral page for anybody who was not signed in on that host.
  The redirect is for a session that was.
- Decide whether a request counts as activity from the **route**, never from a header.
  `Request::ajax()`, `prefetch()` and `isPrecognitive()` each read a header a client sets.
- Put nothing personal in the session. If a task needs to, it revisits section 10 first.
- Do not gate a safety action behind a recent factor.
- Do not extend `ots.session_started_at`. Nothing in OTS may move it forward.
- A test that signs somebody in writes the stamps a real sign-in writes. The gate is never
  switched off for a test and an unstamped session is never excused under the runner.

## Consequences

- Every session signed in before this release ends on its next request.
- Every unspent handoff token issued before the migration is unusable, because the arriving
  session would have no absolute origin. One re-pressed button inside one 60-second window per
  deployment.
- `ots:set-identity-password` and `ots:reset-identity-factors` now reach a session that is already
  signed in. Neither command changes.
- `Contracts\VerifiesCredentials` gains `signOutEverywhere()`, approved while the contract is
  unreleased and nothing outside core implements it.
- `CredentialVersion` gains three methods and `matchesPendingLocked()` becomes a reading of one of
  them, so there is one comparison rather than two.
- `HandoffTokens::issue()` gains a sixth argument and refuses a null.
- On an `ots.public` route a browser carrying a signed-in cookie now causes one primary-key read
  where it caused none. On every declared route the comparison is free.
- A landlord that cannot be reached answers the existing 503 page from the gate and ends no
  session.
- A session of any kind, a stranger's included, now stays in Redis for a day instead of two hours,
  because `session.lifetime` is the store's lifetime. Task T18's rate limit has to bound how many a
  stranger can start.
- There is still no device list and no way to end one named other session. Both wait for a screen
  that wants them.
- Re-authentication for a sensitive action is not in this release.

## History

- 2026-12-27 — Max set the idle time (60 minutes), the absolute time (12 hours) and the one
  sign-out control that ends every session; approved superseding MASTERPLAN's session index;
  decided that the asking session ends too, that one action carries four causes, and that no
  polling marker is built in Phase 2. Built by task T17, PR A.
