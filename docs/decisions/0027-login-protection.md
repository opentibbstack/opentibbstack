# 0027 — Login protection: waits, and what a refused attempt records

Status: Agreed
Date: 2026-12-28
Affects: 0007, 0016, 0017, 0020, 0021, 0022, 0023, 0024, 0026

Raised by Phase 2 task T18, login protection (MASTERPLAN Phase 2 deliverable 14). Every sign-in
surface in Phase 2 ships unthrottled and says so in its own docblock, and eight Open items name this
task. This file decides how an attempt is counted, what a refused one records, and what a wait
answers.

Task T18 ships in three pull requests. This file describes **PR A1**: the waits, the shared
second-factor counter, the known browser, the pseudonym, the bounded record and the settings. The
account lock, the unlock command and the notices are PR B; password rules are PR C; a per-IP layer is
A2. None of the three is described here, and nothing in the code promises them.

## Decision

### 1. A wait that gets longer, and in PR A1 nothing else

Max decided the shape on 2026-12-28: a wait that gets longer after repeated failures, and after a
limit of longer waits the account locks. **PR A1 ships the wait.** Nothing in it locks an account,
nobody is notified, and there is no unlock command: a ladder is cleared by the account being used
successfully, or by an operator setting a password or resetting the factors. The lock is PR B, which
Max confirmed on 2026-12-28 is still wanted — see section 15.

Password stage: five free attempts per account, then 60, 120, 240, 480 and 900 seconds, staying at
900. Second-factor stage: three free attempts, the same ladder. The steps and the ladder's one-day
lifetime are constants on `Identity\AttemptLadder` and are not configurable, for decision 0026
section 13's reason for the 300-second recent-factor window.

The lifetime is a day rather than the length of the current wait, deliberately: a lifetime equal to
the wait would let anybody reset the ladder by going quiet for a quarter of an hour, which restores
full-speed guessing and makes the record of a growing wait unbounded.

### 2. Charge before work, in one script

One `EVAL` per charge: it refuses while a wait is in force and otherwise counts the attempt, starts
the wait that attempt causes, and allows it. Checking a counter and then counting the attempt lets any
number of parallel requests read a count below the limit before any of them increments it, which is
the extra guess this mechanism exists to refuse.

Two things follow and both are the point. Twenty attempts made before any of them finishes allow
exactly six at the password stage and four at the second factor. And a request refused during a wait
is **not counted**, so hammering the endpoint cannot push the ladder higher while somebody waits.

A refused attempt reaches no bcrypt comparison, no HMAC over a shared secret, no signature check and
no row lock — and **spends no challenge**: both passkey paths charge before
`takePasskeyChallenge()`, so a wait leaves the options in the page good rather than making somebody
reload for a request the server never read. The one hash a refused attempt may still pay is the keyed
derivation of section 7, which is one `hash_hmac` over at most 254 bytes.

Laravel's own tools are not used, and this is measured rather than assumed:
`Illuminate\Cache\RateLimiter::hit()` is three round trips with that gap between the first and the
last, and `Illuminate\Cache\RedisStore::increment()` is `INCRBY` with no expiry, so a key it created
would never expire.

### 3. Every attempt is charged, and only a completed sign-in clears a ladder

A `POST /sign-in` is charged whether the password turns out to be right or wrong, with no refund.
Without that, somebody holding a password could write `identity.password_verified` rows without limit
by never pressing Continue.

A completed sign-in clears the password ladder **it went through** and no other, which is why
`Identity\PendingSecondFactor` remembers which one on the server, under `ots.pending_ladder`: a
browser with its own allowance must not clear the shared ladder, and the shared one must not clear a
browser's.

A correct password clears **nothing** on the second-factor counter. That closes the bypass
MASTERPLAN's task T12 row describes: an expired pending session is otherwise replaced by signing in
again with the same password, and the guesses start over.

### 4. One counter for the second factor, and a separate one for enrolment

`ots:limit:2f:<identity_id>`, shared by `POST /sign-in/totp`, `/sign-in/passkey`, `/sign-in/recovery`,
`/re-authenticate` and `/re-authenticate/passkey`. The identity comes from
`PendingSecondFactor::activeIdentityId()` at the sign-in second factor and from the guard at
re-authentication, never from input (AGENTS.md rule 17). That is MASTERPLAN's task T17 row kept
literally: signing out to reach the code screen buys no second set of guesses.

It is cleared by a passed authenticator code, a passed passkey assertion, a spent recovery code and a
passed re-authentication. A spent recovery code clears it even though decision 0026 section 13 refuses
a code as a *recent factor*: the two questions differ, and sixteen hashed Base32 characters, single
use, is not guessing.

**Enrolment is charged against a ladder of its own and never against that counter.** Somebody
enrolling an authenticator whose phone clock is wrong is not an attacker, and must not be able to fill
the ladder that guards the factors their account already holds. The reverse holds too: a full shared
counter never stops an enrolment.

### 5. Three surfaces have no limit, deliberately

`POST /sign-out` and `POST /practice/sign-out`, because a limit must never stop somebody ending their
own session — decision 0026 section 11's rule — and because a stranger pressing either writes nothing
and performs no `UPDATE`: `SignInSession::signOut()` returns without writing when nothing was pending
and nobody was signed in. MASTERPLAN's task T17 row asks for a limit here on the opposite premise and
is narrowed rather than obeyed.

`POST /sign-in/continue` neither charges nor checks: somebody who has just passed a factor must not be
stopped by a counter an attacker filled.

The handoff **exchange** leg has no limit either. It burns the browser handle on its first attempt
whatever the answer (decision 0024 section 3), and a per-practice ceiling would let one stranger block
a whole practice. A refused exchange writes no audit entry, and its CPU cost is unchanged from task
T10; PR A2 looks at that cost.

### 6. Three ceilings, which cap work rather than guesses

`GET /sign-in/totp/enrol` 30, `POST /sign-in/recovery-codes` 5 and `GET /handoff/issue` 20, each per
account per ten minutes. Each guards a cost rather than a credential: a row and an identity-row lock,
ten bcrypt hashes, and a row and a hash. A ceiling never grows and **never audits** — a key an
attacker can rotate must not write a row.

### 7. Every address is keyed the same way, by a keyed derivation

An address that holds no account must wait exactly as one that does: the same waits, the same status,
the same body, the same hash cost. Otherwise the difference is readable off one response and the
sign-in screen's one-sentence refusal was for nothing.

That needs a counter keyed by the address itself, and two of the three ways of deriving one are
forbidden: the folded address in a cache key is AGENTS.md rule 11, and an unkeyed digest is rule 11 in
practice, because the address space is enumerable. So it is a keyed digest —
`Encryption\AddressPseudonym`, HMAC-SHA-256 under `OTS_PSEUDONYM_KEY` with a purpose label inside the
message, truncated to 16 bytes — and that needed proposal 0007, which Max accepted on 2026-12-28.

It is the **second** class in `OpenTibbStack\Core\Encryption`. Decision 0020 section 2 permitted
exactly one and said any other use of a primitive outside the encryption service needs its own
decision; proposal 0007 is that decision, and the reading of rule 14 is unchanged — this class
encrypts nothing, decrypts nothing and touches no key hierarchy.
`skeleton/phpstan-disallowed.neon` is **not** touched: that directory is already the single `allowIn`
entry for `hash_hmac()`. `skeleton/tests/Isolation/IsolationRegistry.php` **is**, because its witness
for the per-tenant key surface measured that the folder held nothing but `Totp.php`.

The key is not `APP_KEY` and is not a data key: losing it costs one reset of every ladder and nothing
else, which is what lets it be generated per installation and never backed up. It must be the same on
every application server. A missing or malformed key refuses to boot outside `local` and `testing`; in
those two, sign-in answers 503 and the log names the **setting**, never the value (AGENTS.md rule 12).

Every value `Identity\EmailAddressInput` refuses shares one fixed handle. There is nothing to derive
from, and one handle means a thousand kinds of rubbish queue behind one ladder.

### 8. A browser that has signed in before keeps its own allowance

Somebody who knows nothing but an address can fill that address's shared ladder and keep it full. A
browser that has **completed** a sign-in for the account is therefore charged against a ladder of its
own, recorded in `identity_known_browser` and addressed by a cookie, `ots_known_browser`.

A practice computer is shared, so a handle is not a person: the table is unique on
`(handle, identity_id)` and the ladder is chosen by the pair, so two people at one keyboard never
share one. At most ten rows per account, oldest by `last_seen_at` evicted; ninety days from
`last_seen_at`, enforced in the query rather than by trusting the cookie's own expiry; and a cookie
value matching no live row is replaced with a fresh handle at the next completed sign-in.

The **row id** is what reaches Redis, never the handle: the handle is a secret while its rows are
live, on decision 0024 section 3's terms for the handoff's browser handle.

It buys one thing: a separate password-stage ladder. Never the password, never a factor, never the
shared counter, and never a wait already in force on its own ladder.

`ots:set-identity-password` and `ots:reset-identity-factors` delete an account's rows and clear its
ladders **after** their own transaction commits, because Redis is not in it — and **nothing in that
step may throw**. The credential is already changed and the entry saying so is committed, so an
exception there would print a failure for work that succeeded and send the operator to run the command
again. So the two ladders keyed by the identity id go first, each browser's ladder by row id next, and
the shared password ladder — the one thing that needs the derivation key — is **skipped** when the key
is unusable, with one line naming the setting and saying the command succeeded. The shared ladder then
expires on its own within a day. Each command reads the account's address inside the same `try` as its
transaction, so an unreachable database there is diagnosed like any other failure rather than throwing
a driver exception carrying the connection details.

**What is left, stated rather than implied:** somebody making one refused attempt every fifteen
minutes keeps a brand-new browser out of that account. The allowance makes that survivable rather than
fatal, and only for somebody who has signed in on that machine before.

### 9. The answer

429 with one sentence that says how long to wait, in **whole minutes rounded up**, with `1 minute` in
the singular. Rounded up because somebody told one minute and refused at fifty-nine seconds reads the
platform as broken; in minutes because nobody reading a screen can use seconds. It is the same sentence
for every kind of address, because the seconds it is built from are the same.

Not the surface's own 422, because nothing about the request was read; and a status of its own is safe
only because all three kinds of address reach it. `Retry-After` carries the **seconds**, which is what
the header is defined as. The sentence names no account state, no practice and no indication that an
account exists.

A client that asked for JSON gets the same sentence and one flag, `wait: true`.
`public/js/passkey.js` reads that flag — never the status code, and never anything rendered from the
body — and shows a fixed sentence from a `data-wait` attribute on all three passkey pages. A wait is
not a refusal: nothing about the ceremony was wrong, so the refusal sentence would send somebody to
look for a broken key. That sentence carries no number, because it is written into the page when the
page is built and would be stale by the time anybody read it; and the script leaves the button alone,
because section 2's ordering means the challenge was not spent.

### 10. The record is bounded by its shape

`identity.sign_in_throttled`, written when a wait **starts or grows** and never once per attempt, with
context `{stage, wait}` and nothing else. One action with three stages rather than three actions,
which is decision 0026 section 12's shape. The actor is never pinned to the account: a refused attempt
proves nobody (decision 0022 section 3).

**No entry at all for an address that holds no account.** There is no `subject_id` to name, nothing a
reader of the log could do with the row, and a dictionary run across a million addresses would
otherwise be five million rows in a table that is append-only and never pruned. Nothing observable to
the attacker changes, because the audit log is not a response.

A failed audit write does **not** change the answer. The wait is already in force, and refusing
differently would hand a reader of the response the difference between an account that exists and one
that does not. The failure is written as one line naming a class.

### 11. Nothing a credential touches reaches a log line or a stack trace

Two rules, and the second is the one that nearly got away.

**Login protection writes composed sentences**, naming a class or a setting, and never calls
`report()` with an exception object: `report()` logs the object, Laravel's formatter writes its stack
trace, and a trace taken underneath `VerifyCredentials::verify()` carries the typed address as a
truncated argument (AGENTS.md rule 11). A driver exception also carries the Redis host and port
(rule 12). Both of this task's exceptions are `dontReport`.

**And every parameter that carries a credential or an address is marked
`#[SensitiveParameter]`.** PHP writes the arguments of every frame into a trace, truncating a string at
fifteen characters, unless `zend.exception_ignore_args` is on — and that is on in the shipped
production `php.ini` and in nothing else, so with it off one reported exception from below
`VerifiesCredentials::verify()` writes the address **and the first fifteen characters of the
password** into the log. The attribute replaces such an argument with
`Object(SensitiveParameterValue)` whatever the setting says, which makes it the only defence here that
does not depend on configuration.

It is on the **published contracts** as well as the implementations, so that an implementer sees the
rule; that changes no signature.
`skeleton/tests/Architecture/SensitiveParameterTest.php` walks both source trees by reflection — an
attribute is a language construct, and a text scan would pass on one written in a comment — and fails
the check command on a `string` parameter named `email`, `address`, `password`, `code`, `token`,
`verifier` or `secret` without it, with two probes so the walk cannot pass by reaching nothing and a
reviewed exception list that is currently empty.
`skeleton/tests/Feature/Identity/SignInTraceTest.php` turns the setting off, fails the audit write
during a sign-in with a correct password, and reads the log.

### 12. It fails closed

A Redis that cannot be reached, and a key that cannot be used, each answer the existing 503 page on
every surface and sign nobody in. Failing open would turn one restarted Redis, or one `CONFIG SET`,
into an unlimited guessing surface against every account at once. `config/cache.php` already states
the house rule in the note that removed Laravel's `failover` store.

A restarted or evicted Redis loses every ladder and every ceiling. There is nothing durable to lose
with it in PR A1, and the operator requirement is `noeviction` on the connection the counters use, or
a Redis database of their own.

### 13. The counters live on the Redis connection, not on a cache store

`Tenancy\SwitchTenantCache` moves the *default* cache store's prefix with the current tenant, which is
right for a cache (AGENTS.md rule 8) and wrong for a counter that has to be one counter wherever it is
asked: a per-practice second-factor ladder would give somebody a fresh set of guesses per practice,
and the handoff legs run on a practice host. A raw `EVAL` goes to a connection in any case. The
connection is `Console\MigrationLock::CONNECTION`, and it carries only
`database.redis.options.prefix`, which no switch-tenant task touches.

### 14. Two settings, refused and never clamped

`OTS_LOGIN_PASSWORD_FREE_ATTEMPTS`, default 5, limits 3 to 10.
`OTS_LOGIN_FACTOR_FREE_ATTEMPTS`, default 3, limits 1 to 10. A value outside the limits and a value
that is not a whole number are each a boot refusal naming the variable and the limits —
`Identity\SessionDeadlines`' shape and its reason.

**What is not configurable, and the files say so:** the ladder steps, the ladder's lifetime, the three
ceilings, the one-counter rule, that enrolment is charged separately, that a refused attempt reaches
no hash, and whether a refused attempt is audited. There is no setting that switches login protection
off.

### 15. The lock is still wanted, and it is PR B

Confirmed by Max on 2026-12-28, after PR A1 shipped a ladder that never stops rising. The shape:

- **wrong passwords alone never lock.** A stranger who does not hold the password can make an address
  wait and can never make it lock;
- **the lock follows a correct password and repeated second-step failures.** How many, and over how
  long, is fixed in PR B;
- **the person, the Tenant Admins of their practices and the platform operator are told**;
- **only an operator unlocks**, with a reason, audited.

PR A1 is built so that PR B adds to it rather than changing it: the lock threshold is counted off the
second-factor ladder that already exists, the account is already identified by id on that key, and
section 10's record already carries the stage a wait was on.

## Rules for coders

- Read or write a limit counter only through `Identity\AttemptCounter`. The literal `ots:limit:`
  appears in that one file, and `LimitKeyBoundaryTest` fails the check command on a second.
- Run no Redis script anywhere else. One `EVAL` per charge is the whole atomicity argument, and a
  second caller is a second place to make it.
- Ask the guard **before** any comparison, any signature check, any transaction, any row lock and any
  challenge consumption.
- Never audit a refused attempt per attempt, and never name an address that holds no account in an
  audit row.
- In login protection, never `report()` an exception. Write a sentence naming a class.
- Mark every parameter that carries a password, a code, a token, a secret or an address with
  `#[SensitiveParameter]`, on contracts as well as implementations.
- Put no address, readable or digested, in a cache key, a log line, a URL, a queue payload or a
  committed fixture. Key an account by its id and a browser by its row id.
- Nothing that runs after an operator command's transaction has committed may throw.
- Do not give a browser's allowance anything beyond a separate password ladder.
- Do not limit a route whose job is to end somebody's own session.
- Never render text from a response body in `public/js/*`. Every sentence a script can show is one of
  its page's own, on a data attribute.

## Consequences

- Every sign-in surface in Phase 2 is throttled, and the eight Open items that said otherwise are
  closed or narrowed.
- `Contracts\VerifiesCredentials::verify()` can now throw two new exceptions, and eight published
  contract methods gain `#[SensitiveParameter]` on a parameter. No signature changes and no contract
  gains a method; every new class is internal (decision 0014 section 3).
- `Identity\PendingSecondFactor::begin()` gains a second argument, and the session gains a fourth
  value under `ots.pending_*`. Decision 0026 section 10's inventory is extended by one machine-only
  value — a keyed pseudonym or a row id — which is not personal data.
- `ots:set-identity-password` and `ots:reset-identity-factors` change behaviour: each now forgets the
  account's remembered browsers and clears its ladders, and neither can fail after its own commit.
  Neither signature changes.
- `public/js/passkey.js` distinguishes a third answer. The three passkey pages gain one data attribute.
- The suite depends on Redis for the counters as well as for the cache, the session and the migration
  lock.
- A platform must set `OTS_PSEUDONYM_KEY` before it serves, outside `local` and `testing`.

## History

- 2026-12-28 — Max accepted proposal 0007 (option B), set the free-attempt allowances and the ladder,
  decided that wrong passwords never lock, and asked for the known-browser allowance. Built by task
  T18, PR A1.
- 2026-12-28 — Three fixes after review: `#[SensitiveParameter]` across the sign-in path with its own
  architecture and trace tests (section 11); the after-commit rule for the two operator commands
  (section 8); the wait sentence, the JSON flag and the script's third answer (section 9), with the
  passkey charge moved ahead of the challenge (section 2). Max confirmed that the lock stays wanted,
  who is told and who unlocks (section 15).
