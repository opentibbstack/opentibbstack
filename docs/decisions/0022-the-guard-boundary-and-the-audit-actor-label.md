# 0022 — Signing in on the central host: the guard boundary and the audit actor label

Status: Agreed
Date: 2026-12-26
Affects: 0004, 0007, 0016, 0017, 0020, 0021

Raised by Phase 2 task T14, which turns the pending second-factor state into a
sign-in on the central host (MASTERPLAN Phase 2 deliverable 5). Three questions
had to be answered before anybody could be signed in: who may call Laravel's
guard, what an audit entry calls a signed-in person, and who an entry is about at
the two moments the guard cannot say.

Recovery codes and the audited operator reset are the rest of task T14 and have
their own decision.

## Decision

### 1. Exactly one class may call Laravel's guard

- **`OpenTibbStack\Core\Identity\SignInSession` is the only class in OTS that may
  reach the guard.** No other class in the packages' sources or in `skeleton/app`
  may name the `Auth` facade, the `auth()` helper, the `auth` container binding, a
  guard contract or the session guard as a type, or `login()`, `loginUsingId()`,
  `onceUsingId()` or `setUser()` on any receiver. The same class owns `logout()`.
- **Enforced by `skeleton/tests/Architecture/GuardCallBoundaryTest.php`**, which
  scans those five reachability paths across `skeleton/app`, `packages/core/src`,
  `packages/ui/src` and `packages/modules` against a one-file allow-list and
  fails the check command. Each scan carries a probe asserting that the allowed
  file really matches, so none of them can pass by matching nothing.
- **The scan reads code, not text.** Every file is reduced to its tokens with
  `token_get_all()` and its comments and docblocks are dropped first. Eight files
  explain this boundary and have to name `Auth::login()` to do it; a plain text
  match could not tell an explanation from a call, and would have made
  documenting the decision the thing that fails. The technique is
  `IdentityAuthConfigTest`'s, which already reads `config/auth.php` that way.
- **`attempt()` and `once()` are deliberately not in the method scan.**
  `VerifyTotp` has a private `attempt()` of its own and a rule that fired on it
  would be a rule somebody switches off. Nothing is lost: a guard's `attempt()`
  can only be reached through the facade, the helper, the binding or an injected
  guard type, and all four are scanned.
- **`$request->user()` is not a guard call** and is not scanned. It reads a
  resolver the framework has already filled, cannot sign anybody in or out, and
  is what `Access\CentralRoute` has refused requests with since task T7.
- **The same sweep pins the pending session keys.** The literal strings
  `ots.pending_*`, `ots.second_factor*`, `ots.factor_*` and
  `ots.passkey_challenge*` appear in `Identity\PendingSecondFactor` and nowhere
  else, so a pass is always read through the window and the identity binding that
  class applies (decision 0021 section 6, MASTERPLAN's task T14 row).
- **This is a Pest test and not a `phpstan-disallowed.neon` entry**, for decision
  0021 section 2's reason applied to the guard: what must be enforced is which
  file may reach a thing, and only one of the five paths is a static call. It is
  not a Deptrac layer either, because `Illuminate\…` lands in "uncovered" and a
  violation would never fire.
- **The guard is reached through the `Auth` facade rather than injected.** A
  constructor parameter would make `CoreServiceProvider` name the guard to fill
  it, and the provider is inside the scanned tree, so the one-file allow-list
  would have become a two-file one for nothing.

### 2. The audit actor label for a signed-in person is `identity:<id>`

- **Never the email address.** `Audit\Actor::user()` takes an `int` and builds the
  label itself from `Actor::USER_LABEL_PREFIX`. The method takes no label at all,
  which is the guarantee: a caller that cannot pass one cannot pass an address.
- **Decision 0016 is unchanged and nothing in it is reinterpreted.** It fixes the
  classification (`encrypted`, not searchable), the NOT NULL rule, the `unknown`
  fallback and the ban on an index, and says nothing about what the label holds.
  Decision 0017 says nothing about the actor label at all.
- **Why.** An audit row is never updated, never re-wrapped (decision 0016 section
  2) and never pruned by design, so an address written into `actor_label` is
  permanent personal data that no erasure path in OTS can reach — while
  `actor_id` already answers every query the label cannot, and the Phase 4 audit
  viewer resolves an id against the live identity row. The spelling is decision
  0020 section 4's, which already made the `otpauth://` label `identity:<id>`.
- **A released migration says otherwise and is not edited.** Line 33 of
  `skeleton/database/migrations/landlord/2026_12_14_000300_create_identities_table.php`
  says "The impersonation banner and the audit actor label use the email address
  instead." That sentence is wrong from task T14 onward. AGENTS.md rule 23 forbids
  editing a released migration, so this file is the record, and the T14 classes
  repeat it where a reader would otherwise believe the docblock. Line 54 of the
  same file says the encrypted `actor_label` is the one place an address **may**
  be stored, which is a permission rather than an obligation; OTS does not take
  it.
- **The impersonation banner is not decided here.** Task T16 owns it, and it may
  need a second field rather than a second spelling of this one.

### 3. Who an entry is about at the two moments the guard cannot say

- **`OpenTibbStack\Core\Audit\ActingIdentity` pins the actor to one identity for
  the length of one audited write.** `Audit\ActorResolver` reads it first, ahead
  of every other branch.
- **It exists because two entries are written while the guard disagrees with the
  truth.** `identity.signed_in` is committed **before** `Auth::login()`, so a
  landlord database that cannot be written leaves nobody signed in rather than
  somebody signed in with no entry (AGENTS.md rule 18). `identity.signed_out` is
  written **after** the session is gone, for the opposite reason: refusing to sign
  somebody out because the audit log is unreachable would leave a verified session
  open. At both instants nothing is signed in, so without the pin a person's own
  sign-in would be the one act missing from "everything this account did", which
  decision 0016 names as the second query anybody asks.
- **It is not a way for a caller to choose an actor** (decision 0016: the actor is
  resolved by the framework). It takes an `int` and never an `Actor` and never a
  label; the id is read from the pending session on the server (AGENTS.md rule
  17); and **exactly one class calls it**, `Identity\SignInSession`, with
  `skeleton/tests/Architecture/ActingIdentityAllowlistTest.php` failing the check
  command if a second appears or if a fifth file so much as names the class. The
  method is `whileActingAs()` and not `during()`, because
  `Tenancy\TenantWriteGate` already has a scoped-permission method by that name
  and a scan for it would be a list of exceptions rather than a rule.
- **The pin is restored, not cleared.** `whileActingAs()` puts the previous value
  back in a `finally`, so a nested call cannot leave a stale identity behind and a
  throw cannot leak one into the next entry written in the same request — which
  matters, because the sign-in audit write throws on purpose.
- **Signing out carries the account only when there was one.** A sign-out that
  ends a session which was only ever *pending* keeps the `system` actor: a
  verified password is not a signed-in person.
- **The password step and both factor steps keep the `system` actor.** A correct
  password on its own does not prove the person at the keyboard, `subject_id`
  already names the identity, and the one place an account becomes an audit actor
  is the sign-in itself.
- **`ActorResolver`'s order is: the pinned identity, then the console, then the
  signed-in account, then `system`.** The console check stays ahead of the guard
  because a console process has no request and no session, and because the whole
  test suite runs with `runningInConsole()` true — reversing the two would make
  the actor of an entry written by an Artisan command depend on whatever a
  feature test had signed in. The pinned branch being first is also what lets the
  sign-in and sign-out actors be asserted over real requests with nothing
  rebound.
- **The signed-in id arrives as a closure, and the closure names `SignInSession`
  rather than the guard.** Section 1 would otherwise be broken by its own wiring:
  a provider that named the guard to build the resolver would be a second file in
  the allow-list.
- **The closure is also what prevents a construction cycle.** `AuditLog` holds
  `ActorResolver`, `ActorResolver` would otherwise hold `SignInSession`, and
  `SignInSession` holds `WritesAudit`, which is `AuditLog`. The closure is invoked
  at write time and never while anything is constructed, so either resolution
  order terminates: resolving `WritesAudit` first builds `AuditLog`,
  `ActorResolver` and `ActingIdentity` with no reference to `SignInSession`, and
  resolving `SignInSession` first builds those three through its `WritesAudit`
  dependency, again without the closure running. `ActingIdentity` is a singleton
  with no dependencies of its own, which is what lets the resolver and the
  sign-in path hold the same one.
- **Failure and recursion both fall back to `system`.** The lookup is a query on
  the landlord database; if it fails the actor is `system`, and nothing is
  reported from the resolver because the audit `INSERT` runs on that same
  connection and reports the outage with a driver diagnosis a moment later. It is
  not `unknown`, which decision 0016 reserves for an actor the system cannot
  *name* rather than one it cannot look up. A `resolve()` entered while already
  resolving answers `system` instead of recursing; nothing does that today, and
  the guard is a model event or a user provider away.

## Why

### Why a Continue step, rather than signing in when a factor passes

Decision 0021 section 6 permits enrolling a further factor only from a pending
session that has already passed one, and the enrolment screens declare
`ots.central:pending`. Signing somebody in the instant a factor passed would have
ended the pending session and made "add a passkey" unreachable for the one
session that is allowed to use it. So the pass stands, the second-factor page
offers what is still possible, and the person asks to finish when they are done.
No part of decision 0021 changes for this.

### Why the row is read again at the guard

A pending session carries an identity id and two marks and can be ten minutes
old. Between the pass and the Continue the row may have been deleted, its
password taken away or its last factor removed, and a session is client-held
state whose claims about an account are claims rather than facts (AGENTS.md rule
17). The account-type rule is asked again through the one class that holds it,
`Identity\MaySignIn`, which is decision 0020's rule for coders kept literally
rather than copied into a second `match`.

### Why sign-out ends the session before it touches the guard

`SessionGuard::logout()` calls `user()` first, and `user()` resolves the account
through the user provider — a `SELECT` on the landlord database, run before
anything is cleared. Written the obvious way round, an unreachable landlord
throws out of the guard and leaves a signed-in session standing, which is the one
outcome a sign-out must not have. Capturing the id, invalidating the session and
only then calling the guard makes that impossible: by then the guard's own
session key has gone with everything else and `user()` reaches no database.

## Rules for coders

- Never call Laravel's guard. If something needs a signed-in session, it needs
  `OpenTibbStack\Core\Contracts\CompletesSignIn` or a task that extends
  `Identity\SignInSession`. `GuardCallBoundaryTest` fails the check command on a
  second file, and that test is never relaxed with an allow-list entry.
- Read a pending second factor through `Identity\PendingSecondFactor` and never
  from a session key.
- Build a user actor with `Audit\Actor::user($id)`. Do not add a label parameter
  back to it, and do not put an email address in any audit column.
- Call `Audit\ActingIdentity` from `Identity\SignInSession` and nowhere else. If
  a later task needs to attribute a write to an account, resolve the account from
  the guard rather than pinning it.
- Audit a sign-in before calling the guard, and audit a sign-out after ending the
  session. Let the first failure through; tolerate the second and report it.
- Re-read the identity row at the moment the guard is called. A pending session
  is up to ten minutes old.
- Do not widen `ots.central:pending` to admit a signed-in session. The mode is
  narrow on purpose, and the narrowness is the enforcement.

## Consequences

- The guard boundary is a new architecture test every later task has to stay
  inside: a second caller fails the check command rather than being reviewed.
- `Audit\Actor::user()`'s signature narrows from `(int, string)` to `(int)`. It is
  a core internal with no production callers before this task, so nothing breaks;
  task T16 may need a second field for an impersonator, which is its decision.
- `Audit\ActorResolver` gains two constructor arguments. Three test files that
  build one by hand are updated; nothing else constructs it.
- `Identity\VerifyCredentials::AUDIT_ACTION_SIGNED_OUT` moves to
  `Identity\SignInSession`, which is where sign-out now lives. One action, one
  home, as every other audited class already does it.
- A released migration's docblock is knowingly out of date and this file is the
  record. Nothing else in the repository may be edited to agree with it.
- `Identity\PendingSecondFactor` gains two session keys, `ots.factor_at` and
  `ots.factor_method`, which survive a completed sign-in for task T17's
  re-authentication and the Phase 4 dashboard. They are separate keys and not a
  renaming: the pending keys are read through a window and an identity binding
  that a signed-in session has nothing to bind to.
- `GET /account` is the first route to declare the bare `ots.central`, so that
  mode is exercised for the first time since task T7 built it.
- Nothing can end a session that is already signed in: Phase 2 has no session
  index, no sign-out-everywhere and no `AuthenticateSession` in the stack.
  Deliverable 13 (task T17) owes all three.
- The sign-in path is unthrottled like every other sign-in surface, and nothing
  from Phase 2 is released before task T18.

## History

- 2026-12-26 — Raised and drafted by Phase 2 task T14, PR A. The one-caller rule
  for `ActingIdentity`, the closure that keeps the provider from naming the guard,
  the sign-out ordering, and keeping the `system` actor on the password and
  factor steps were decided by Max.