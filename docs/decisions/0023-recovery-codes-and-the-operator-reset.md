# 0023 — Recovery codes, the credential version, and the audited operator reset

Status: Agreed
Date: 2026-12-26
Affects: 0004, 0007, 0016, 0017, 0020, 0021, 0022

Raised by Phase 2 task T14, PR B, which ships the rest of deliverable 5: the recovery
codes deliverable 5 names, and the operator reset decisions 0020 and 0021 both record
as owed. Decision 0022 covered the guard boundary and the audit actor and said in
terms that "recovery codes and the audited operator reset are the rest of task T14 and
have their own decision". This is that decision, and it describes what was built.

Five questions had to be answered before a code could be issued: what a code is and how
it is stored, who may create one, what stops a pending session from outliving the
password it was opened on, what an operator reset does, and what a refused "Continue"
leaves behind.

## Decision

### 1. What a recovery code is, and what a row holds

- **Ten codes per identity, single use, shown once.** Ten survives a lost phone and a
  lost laptop without being a list somebody keeps in a drawer for years. A code is
  spent on first use and is never shown again, because a code that can be read twice is
  a password with extra steps.
- **15 bytes from `random_bytes()`, Base32 (RFC 4648) with no padding, 24 characters,
  shown in six groups of four.** 120 bits divides by 5 exactly, so there is nothing to
  pad and no `=` for a person to mistype. Base32 and not hexadecimal, because
  the same 120 bits take 24 characters rather than 30 and the alphabet leaves out 0, 1, 8
  and 9, so nobody has to tell a zero from the letter O or a one from the letter I; groups
  of four, because that is how a person reads 24 characters off a screen without losing
  their place. `Str::random()` is not used, for decision 0020's reason: it yields
  letters and digits, not random bytes.
- **The first 8 characters are a plain selector; the last 16 are hashed.** The selector
  finds at most one row; the verifier is what acceptance depends on. The split is what
  makes an attempt cost one hash comparison instead of one per stored code. A selector
  is not a credential, because it cannot be presented on its own — the call decision
  0021 section 4 already made for `credential_id`.
- **Spaces and hyphens are stripped on the way in and lower case is folded up.** A
  person types or pastes what they saved, however they saved it. Anything that is not
  then exactly 24 characters of the alphabet is refused at the same cost as a wrong
  code, compared as two empty strings so the comparison still runs and cannot match —
  the shape `VerifyTotp` uses for a submitted value that is not six digits.
- **The hash is the framework `Hasher`**, which is bcrypt here, exactly as
  `identities.password` is. Not `hash_hmac` and not a bare digest: decision 0020
  section 2 permits one class in `Encryption` to call a primitive and this is not it,
  and a credential compared against a stored value is what the framework hasher is for.
  AGENTS.md rule 14 is untouched: the facade and the manager are not primitives.
- **Table `identity_recovery_code`, classified in its migration.** `selector` plain and
  justified; `code_hash` plain and justified, being a bcrypt digest and never the code;
  `used_at`, `identity_id`, `id` and the timestamps plain. **No `key_ref` column and
  nothing for Phase 3 deliverable 11 to re-wrap**, because nothing on this table goes
  through `OpenTibbStack\Core\Casts\EncryptedText`.
- **Unique on `(identity_id, selector)` and not on `selector` alone.** The identity is
  always resolved on the server before the lookup, so a platform-wide index buys
  nothing and would turn a 40-bit birthday collision into a creation failure.
- **No index on `code_hash`, now or later** (AGENTS.md rule 13).

### 2. One hash comparison per attempt, and the database decides single use

- **Exactly one `check()` and exactly one `SELECT` on every path**, whatever the
  answer. No codes at all, an unknown selector, a wrong verifier, a code already spent,
  a value that is not a code, an account with no confirmed factor, a session opened
  before the credentials changed, and an accepted code all cost the same, because a
  refusal that skipped the comparison would answer faster than one that did not.
  `Identity\DummyCredential` is what is compared against when there is no usable row,
  and the answer is discarded — the class task T9 built for exactly this.
- **Every gate is read after the comparison**, never before it, for the reason
  `VerifyCredentials` reads the account type after the hash.
- **A recovery code requires a confirmed factor.** `verify()` enforces the same rule
  `ChoosesSecondFactor::offersRecovery()` publishes: the identity must hold a confirmed
  authenticator or at least one passkey. A recovery code is a way back into an account
  that has a second factor, never a substitute for enrolling one, and enforcing that on
  the page alone would be hiding a button (AGENTS.md rule 16).
- **Single use is decided by the database.** `UPDATE … WHERE id = ? AND used_at IS
  NULL` with the affected-row count checked, in one transaction with the audit entry. A
  `SELECT` then an `UPDATE` lets two concurrent POSTs share one code. This is the shape
  `VerifyTotp::accept()` and `VerifyPasskey::advance()` already use.
- **A refused code writes no audit entry** until task T18 bounds it, for the reason
  tasks T9, T12 and T13 each give: an unauthenticated POST appending to an append-only
  table that is never pruned by design is an unbounded growth path.

### 3. Codes are created by one explicit POST, from a session that has passed a factor

- **One POST, declared `ots.central:pending`, and nothing else.** Never a GET: a GET
  that mints credentials can be triggered from an `<img>` tag, and a GET that reissued
  them on reload would hand a fresh set to a back button.
- **Never inside a factor enrolment or verification response.** The TOTP and passkey
  responses are unchanged from tasks T12 and T13. Folding creation into them would mean
  somebody shown ten codes in passing, in a response whose job was something else, and
  would make "did this session create codes" depend on which screen they came through.
- **The creating session must have passed a second factor** (decision 0021 section 6's
  rule, read through `Identity\PendingSecondFactor`). A password holder may not mint a
  recovery credential.
- **The response carries `Cache-Control: no-store`**, as every response carrying the
  TOTP secret does (decision 0020). A shared browser, a proxy or a back-button restore
  must not be able to produce credentials that were shown once.
- **There is no second render.** They exist in one response and nowhere else. That page
  carries the Continue control and tells the person to save the codes before they
  leave, so saving them and finishing the sign-in are one path rather than two.

### 4. A sign-in is not completed while the identity holds no unused code

- **`Identity\SignInSession::complete()` refuses it**, on the server, after every other
  check has passed. MFA is mandatory for practice users and platform admins and a lost
  phone must not be a permanent lockout, so the codes are part of enrolment and not an
  optional extra somebody declines once and regrets later.
- **Every refusal but this one ends the pending session, and audits it.** `complete()`
  calls its own sign-out, which captures the id, invalidates the session and writes
  `identity.signed_out` under the `system` actor — a session that was only ever pending
  is not a signed-in person (decision 0022 section 3). This is not a convenience: a
  refusal leaves a *pass* in the session, and a pass is what decision 0021 section 6
  permits enrolling a further factor on, so a refused session left standing is a session
  that can still add one. The caller no longer ends it, which also means there is one
  place that does. The session is ended **after** the transaction has closed, never
  inside it: the sign-out writes its own entry, and nesting that inside a transaction
  about to be rolled back would throw the entry away with it.
- **The missing-codes refusal leaves the session standing**, because it is the one
  refusal the person can act on. They are returned to the second-factor page, where the
  create-codes POST is waiting.
- **`ChoosesSecondFactor::recoveryCodesRemaining()` is how a caller tells the two
  apart**, and it answers `null` unless the session is still pending, has passed a
  factor and matches the credential version. It is a fact about the account, not a
  refusal reason: decision 0022's rule that `complete()` carries no reason is unchanged.
- **The order of the last two checks is load bearing.** The credential version is
  compared first and the unused-code count second. An operator reset deletes the codes
  *and* raises the version, so a session stale by a reset also has no codes; checked the
  other way round it would be read as one that merely needs new codes, and kept alive —
  which is the one session a reset exists to kill.
- **The count is shown only after a factor has passed, and only when three or fewer
  remain.** Before a factor has passed it is a fact about an account that the person at
  the keyboard has not proved they are; above three it is noise.

### 5. Replacing a set that still has unused codes needs a strong pass

- **With unused codes left, replacement needs a pass by an authenticator app or a
  passkey.** Otherwise a stolen code is a path to ten fresh ones, which turns a
  single-use credential into a renewable one.
- **With none left, any pass will do**, including one earned with the last code. The
  alternative is a lockout created by the rule that exists to prevent lockouts.
- **The second-factor page carries the control**, because a rule with no door is a rule
  nobody can obey: there is no other way to reach a replacement while unused codes
  remain. `VerifiesRecoveryCodes::mayReplace()` is what the page asks, and
  `createCodes()` re-checks it under the lock.
- **Accepted, and stated plainly: a recovery pass can enrol a passkey, and a pass by
  that passkey can then replace the set.** So holding the password plus one unused code
  is enough to take over the second factor of an account. That follows from section 7's
  answer — a recovery code is a full second factor for enrolment — and it is the price of
  recovery being self-service at all. The controls around it are that a code is
  single use, that creating or replacing a set is audited, and that an operator can take
  the account back with `ots:reset-identity-factors` at any time. Narrowing it would mean
  deciding that a recovery code buys a sign-in but not an enrolment, which is a different
  decision and would leave a passkey-only account on a passkeys-off installation with
  nowhere to go.

### 6. Every transaction locks the identity row first, and a version is raised in SQL

- **The identity row is locked with `lockForUpdate()` before any factor or code row is
  read or written**, in every transaction this task opens or extends — the shape
  `AddIdentityMembership` uses. One lock order across the whole identity path, so two of
  these transactions cannot deadlock against each other.
- **A credential version is raised in SQL**, with the query builder's `increment()` over
  a constant column name, and never from a value loaded earlier in the request. A
  read-modify-write would lose a concurrent raise, which is the one thing this counter
  must not do. Nothing in the statement comes from input, so AGENTS.md rule 21 is
  untouched.
- **A whole code set is hashed before the transaction opens.** Measured on the
  development machine: ten bcrypt hashes at the shipped `BCRYPT_ROUNDS=12` take 1.84 s,
  and holding a landlord transaction and a row lock open for that long is not
  acceptable. (The test suite runs at `BCRYPT_ROUNDS=4`, where the same ten take 8.2
  ms.)

### 7. A credential version, so a stale pending session cannot act

- **New column `identities.credential_version`, plain, NOT NULL, default 1.** Raised by
  `ots:set-identity-password` and by `ots:reset-identity-factors`.
- **`PendingSecondFactor::begin()` records the version from the row that was read
  before the password was compared**, never from a fresh read. A password change or a
  reset that commits during the comparison therefore leaves the session holding the old
  version, and every gated step below refuses it. A fresh read afterwards would have
  stored the new version and handed the holder of the old password a session that looked
  current.
- **Why it is needed at all.** Taking the password away is not enough. A pending session
  is good for ten minutes and, during those ten minutes, somebody who learned the old
  password can still enrol a factor, create recovery codes or finish a sign-in — so the
  operator who has just reset the account has not yet taken it back. The version is what
  makes the change retroactive across the window.
- **One class holds the check: `Identity\CredentialVersion`.** Its callers, and the form
  each uses:

  | Caller | Form |
  | --- | --- |
  | `VerifyTotp::beginEnrolment()` (the whole method) | locked |
  | `VerifyTotp::accept()` — `confirmEnrolment()` and `verify()` | locked |
  | `VerifyPasskey::enrolmentOptions()` | plain read |
  | `VerifyPasskey::store()` | locked |
  | `VerifyPasskey::advance()` | locked |
  | `RecoveryCodes::createCodes()` | locked |
  | `RecoveryCodes::verify()` | locked |
  | `SignInSession::complete()` | locked |
  | `SecondFactorLanding::recoveryCodesRemaining()` | plain read |

  The locked form reads the identity row under `FOR UPDATE` inside the transaction that
  does the write, so the check cannot be won by a request arriving between the
  comparison and the write. The plain form is for a step that renders and stores nothing
  about the account. `VerifyPasskey::requestOptions()` and the code screen are
  deliberately not gated: neither shows, creates, confirms or spends anything, and the
  acceptance behind both is locked.
- **Showing the time-based secret is a writing step.** The enrolment screen inserts the
  factor row on its first call, so the whole of `beginEnrolment()` runs inside one
  transaction that locks the identity row, compares the version, asks the enrolment
  rule, and only then reads or creates the row. A plain read would let a stale session
  racing a reset plant a secret it knows, which the real person would then be shown and
  would add to their authenticator app.
- **A version mismatch is never a counter regression.** `VerifyPasskey::advance()` tells
  a mismatch apart from a compare-and-swap that affected nothing, so a stale session
  presenting a valid assertion is refused silently and never reaches
  `identity.passkey_counter_regressed`. That action is the only audited refusal in Phase
  2 and the Phase 4 security dashboard reads it as possible credential cloning; a stale
  session is not that.
- **A session that cannot say which version it saw is refused.** Fail closed, one answer
  for every cause. This is also what happened to every session that was pending when the
  migration ran: those people signed in again, which costs one re-typed password inside
  one ten-minute window per deployment.
- **Nothing is built for signed-in sessions.** Task T17 reuses this column for
  re-authentication and sign-out-everywhere. Until then a session already signed in
  survives both commands.

### 8. Storing a factor re-checks who may enrol, and closes the unconfirmed door

- **`SecondFactorEnrolment::permits()` is re-asked inside the locked transaction on
  every path that stores a factor**, and on every time-based enrolment step: creating
  the row, showing an existing unconfirmed row, and confirming it. Without it, two
  pending sessions for an account with no factor could each pass the unlocked check and
  each store a "first" factor of a different kind — the state decision 0021 section 6
  exists to prevent, reached by a race rather than by a missing rule.
- **Decision 0021 section 6 is narrowed here, deliberately.** It said an unconfirmed
  time-based enrolment "may **always** be finished", and `VerifyTotp` read that
  literally: an unconfirmed row was let through without asking `SecondFactorEnrolment`
  at all. From task T14 such an enrolment may be finished only **while that rule still
  permits it** — that is, while the account holds no confirmed factor, or while this
  session has passed one. An abandoned half-setup is still finishable by the person who
  abandoned it, which is what the exemption was for.
- **Storing a passkey deletes any unconfirmed `identity_totp` row in the same
  transaction**, audited. Otherwise somebody holding only the password could finish an
  abandoned setup after the account had become protected by a passkey, which turns the
  exemption into a bypass. There is no unconfirmed state for a passkey, so the reverse
  direction does not exist.
- **Setting a password discards an unconfirmed enrolment too.**
  `ots:set-identity-password` deletes an `identity_totp` row whose `confirmed_at` is
  null, in the same transaction as the password. Somebody holding the old password may
  have been shown that secret, and a secret that has been seen is not one that should
  finish enrolment under a new password. A **confirmed** row is untouched: that is a
  working second factor, and removing it is the reset's job, with a reason and a typed
  confirmation.

### 9. The operator reset

`ots:reset-identity-factors`, interactive only, refusing `--no-interaction`.

- **The identity is named by `--id` or by a hidden address prompt.** With `--id` the
  address is not asked for at all, and there is **no address option**: a value on the
  command line is in the shell history and in the process list, which is the whole reason
  the prompt exists. The prompt uses `secret()` with the echoing fallback switched off,
  unlike `ots:create-identity`, which echoes what is typed — an operator running a reset
  is usually reading an address off a ticket, often on a shared screen, and an address is
  treated as encrypted data (decision 0017). An address that matches no account is
  refused with the same sentence as one that is not an address, so a terminal's
  scrollback is not an account-existence oracle.
- **A reason is required**, as decision 0007 requires for an action of this kind,
  prompted for rather than passed, because an option value is written to the shell
  history and is visible in the process list.
- **A typed confirmation: the identity id, retyped.** The mistake worth catching is
  resetting the wrong account, and only retyping the id catches it.
- **In one transaction, locking the identity row first:** delete the TOTP row, every
  passkey and every recovery code; set the password to null and raise the credential
  version in one `UPDATE`; write `identity.factors_reset`. The password goes in the same
  transaction as the factors, so there is no instant at which the account has a password
  and no second factor.
- **The audited counts come from the rows actually deleted**, not from the numbers shown
  before the prompt. The summary is a courtesy; the audit entry is the record, and a row
  that appeared or vanished between the two is counted as it was.
- **The entry's actor is the console actor.** `Audit\ActingIdentity` is not called and
  may not be: decision 0022 section 3 allows exactly one caller, which
  `ActingIdentityAllowlistTest` pins, and a command has no session to resolve an account
  from.

### 10. First enrolment from a password-only session is accepted for Phase 2

MASTERPLAN's open item asked whether first enrolment needs a stronger proof, for example
a code issued by an operator. It does not, for Phase 2. The controls are sections 6, 7
and 8: the window is ten minutes; a password change or a reset refuses every pending
session opened before it, at every step that shows or stores a factor secret, creates or
spends a recovery code, or completes a sign-in; the enrol screen takes a lock on the
identity row before it creates anything; an unfinished enrolment is discarded with the
password that could see it; and an operator can take an account back at any time, with a
reason, audited. An operator-issued enrolment code is a second credential to deliver,
store and expire, and no deliverable asks for one.

**The residual is stated rather than hidden.** An unconfirmed time-based secret is still
returned again to any session holding the **current** password, because
`beginEnrolment()` deliberately returns the same secret while enrolment is unconfirmed so
that a reload does not break an authenticator already given it (decision 0020, task T12).
So somebody who knows the current password can be shown a secret the real person was
shown earlier. That is part of this accepted risk, and the practical control is
unchanged: have the person enrol immediately after the password is handed over.

### 11. Audit actors, and what may not be in a context

| Action | Written from | Actor |
| --- | --- | --- |
| `identity.recovery_codes_created` | a pending session | `system` |
| `identity.recovery_code_used` | a pending session | `system` |
| `identity.totp_enrolment_discarded`, when a passkey is stored | a pending session | `system` |
| `identity.totp_enrolment_discarded`, from `ots:set-identity-password` | the console | the console actor |
| `identity.factors_reset` | the console | the console actor |

The three written from a pending session keep the `system` actor, as decision 0022
section 3 sets: a correct password and a passed factor are not a signed-in person, and
the one place an account becomes an audit actor is the sign-in itself. One action name
with two actors is deliberate: it is the same fact about the same row reached two ways,
and `ActorResolver` already tells a console process from a request. (In the test suite
the console branch stores `cli`, because the whole suite runs with
`runningInConsole()` true; a real HTTP request stores `system`.)

No context key holds `key`, `password`, `secret` or `token` at any depth —
`AuditContext` would refuse it, and the point of saying so is that it is not worked
around with a spelling. No code, selector, verifier, label or address reaches any audit
column, log line or message. `subject_id` is the identity's row id and `tenant_id` is
null, because an identity belongs to the platform and not to a practice. **The spend
entry does not say how many codes are left**: that is a fact about somebody's
credentials in a log that is never pruned, and no deliverable needs it.

## Why

### Why a selector, rather than hashing the whole code

Without one, an attempt either hashes the submitted value once and looks it up by hash —
which forces an unsalted digest, so a landlord dump becomes a lookup table — or compares
it against every stored row, which is ten bcrypt operations per attempt and a cost that
varies with how many codes are left. A plain selector plus a hashed verifier gives one
indexed lookup and one comparison, with nothing in the dump that can be presented.

### Why bcrypt and not a fast digest

The reason `identities.password` uses it. 80 bits of Base32 does not need stretching to
resist an offline attack, but a fast digest here would be a second credential-comparison
idiom in one codebase, and the day somebody shortens a code it would be the wrong one.
One hasher, one habit. The cost is paid at creation, not at every attempt, and it is
paid outside the transaction.

### Why the version is a counter on `identities` and not a session table

A session table belongs to deliverable 13 (task T17) and needs its own decision about
what a session row holds. A counter answers the narrower question this task actually has
— "was this pending session opened before the credential changed" — in one integer, on
the row the credential is on, read by primary key in the same statement that locks it.

### Why a refused Continue ends the session

Because the alternative was worse and was nearly built. Asking "does this account hold
zero unused codes" to decide whether to keep the session alive sends a session that is
stale by a **reset** back to the second-factor page — a reset leaves no codes either — and
keeps alive exactly the session the reset was meant to kill. So the refusal that may keep
a session is the one that names its own cause, it is checked last, and every other
refusal ends the session where the refusal is decided.

### Why a reset leaves the account with no password

An account whose factors have been reset must not be reachable by anybody holding the old
password, including the person who asked for the reset and including the operator.
Nulling the password makes the next step explicit: an operator sets a new one with
`ots:set-identity-password` and hands it over, and the person enrols again.

## Rules for coders

- Generate recovery codes with `random_bytes()`, never with `Str::random()`.
- Compare a code's verifier through the framework `Hasher`, exactly once per attempt,
  against `DummyCredential` when there is no usable row, and read every gate after the
  comparison.
- A recovery code is accepted only for an identity that holds a confirmed factor. Do not
  enforce that on a page alone.
- Spend a code with a conditional `UPDATE` whose affected-row count is checked, in the
  same transaction as its audit entry.
- Create codes from one POST and never from a GET, never inside a factor response, and
  only from a session that has passed a factor. Send `Cache-Control: no-store` on the
  response that shows them, and never show them twice.
- Hash a whole set before opening the transaction. Lock the identity row inside it, and
  before any factor or code row.
- Raise a credential version in SQL, never from a value loaded earlier.
- Ask `Identity\CredentialVersion` before showing or creating a factor secret, confirming
  or storing a factor, creating or spending a recovery code, or completing a sign-in.
  Under a lock when the step writes. Do not add a second copy of that comparison.
- Re-ask `SecondFactorEnrolment::permits()` inside the transaction that stores a factor,
  and at every time-based enrolment step. An unconfirmed enrolment may be finished only
  while that rule permits it.
- Never let a credential-version mismatch reach `identity.passkey_counter_regressed`.
- `complete()` ends the pending session on every refusal but the missing-codes one, after
  its transaction has closed. Do not end it again in a caller, and do not add a refusal
  that leaves it standing without saying here why.
- Treat a selector as a handle and a verifier as a credential. Neither reaches a log, a
  message, a URL, a cache key, a queue payload or a committed fixture. Identify a code
  row by `id` and an account by `identity_id`.
- Do not widen the code length, the alphabet or the count without a new decision.

## Consequences

- Phase 3 deliverable 11 gains **nothing**: no column added here is encrypted, so the
  re-wrap list and its dump-scan check are unchanged.
- `Identity\PendingSecondFactor` gains one session key,
  `ots.pending_credential_version`, under the prefix `GuardCallBoundaryTest` already
  pins. It is cleared when a sign-in completes, because a signed-in session has nothing
  to compare it against.
- `OpenTibbStack\Core\Contracts\ChoosesSecondFactor` gains one destination and two
  methods, under accepted proposal 0006. A new published contract,
  `Contracts\VerifiesRecoveryCodes`, is added; a new contract is not a change to one, so
  it needs no proposal of its own.
- `CompletesSignIn` is unchanged, and `complete()` still answers a bool with no reason.
- `GET /sign-in/totp/enrol` now runs inside a landlord transaction and takes a row lock.
  It is a page render that writes, which it always was; the transaction makes that
  visible. On an endpoint that is unthrottled until task T18, that is also a lever
  against one account's enrolment: the lock is held for one `SELECT` and at most one
  `INSERT`, and a request that cannot take it answers 503 rather than carrying on.
- Three test files now commit their rows (`Tests\Support\CleansLandlordRows`) because
  they open a second database connection, and that trait's delete list gains the three
  factor tables.
- Every recovery surface is unthrottled until task T18, like every other sign-in surface,
  and nothing from Phase 2 is released before T18.
- A code set shown and lost cannot be shown again, and replacing it while unused codes
  remain needs a pass by an authenticator app or a passkey. Somebody who loses the
  printout *and* whose only factor has become unusable needs section 9.
- The reset takes an account back from the next sign-in onward and does nothing about a
  session already signed in. Task T17 owes sign-out-everywhere, and the reset is not
  complete until it ships.
- A reset that commits between `complete()`'s commit and `Auth::login()` still signs
  somebody in. One function call wide, and task T17's to close.
- `identity_recovery_code.used_at` and `identities.credential_version` can both be moved
  backwards by a hand-written `UPDATE`, like `identity_totp.last_step` and
  `identity_passkey.sign_count` before them. Closed by decision 0007's narrower MySQL
  account in Phase 4.
- The Phase 4 audit viewer gains four actions: `identity.recovery_codes_created`,
  `identity.recovery_code_used`, `identity.totp_enrolment_discarded` and
  `identity.factors_reset`.
- `Identity\RecoveryCode` holds a second RFC 4648 Base32 encoder, because
  `Encryption\Totp`'s is private and the isolation registry's witness asserts that
  namespace holds nothing but `Totp.php`. Twelve lines, duplicated knowingly.

## History

- 2026-12-26 — Raised and drafted by Phase 2 task T14, PR B. The locked enrolment screen,
  the narrowing of decision 0021 section 6, the ordering of the two checks in
  `complete()`, the "no counter regression for a stale session" rule, the lock-first rule
  and the SQL raise were decided by Max.
