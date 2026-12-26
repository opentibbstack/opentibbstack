# 0006 — A recovery destination and two questions on the second-factor landing contract

Status: Accepted, 2026-12-26. Recorded as decision 0023.
Affects: 0014, 0021, 0022, 0023
Raised by: Phase 2 task T14, PR B, for MASTERPLAN Phase 2 deliverable 5 ("MFA: time-based
codes and passkeys … Recovery codes")

## The problem

`OpenTibbStack\Core\Contracts\ChoosesSecondFactor` is published API (decision 0014 section
2) and is where core answers "which second-factor screen should this pending session see".
Recovery codes add three facts it cannot express, and all three have to be decided on the
server (AGENTS.md rules 16 and 17), so none of them can be worked out in a template or read
from a request.

1. **A screen that is not in the slug set.** Task T13's `DESTINATION_UNAVAILABLE` is a dead
   end: the account's only factor is a passkey and the installation has switched passkeys
   off. From task T14 that is a dead end only for an account with no recovery codes. With
   codes the person can type one, and the landing has no way to say so. The contract already
   anticipated this: "this one gains a case the moment task T14 ships recovery codes".
2. **Whether to offer a recovery link on a screen that is working fine.** The code screen,
   the passkey screen and the wrong-host page should each link to recovery, but only when
   the account holds an unused code — a link to a screen that refuses everything is worse
   than no link. The wrong-host page especially must offer it, so nobody spends a code
   because they opened the wrong address.
3. **How many codes are left, and whether Continue will refuse.** Decision 0023 section 4
   refuses to complete a sign-in while the identity holds no unused code, shows the count
   only after a factor has passed and only when three or fewer remain, and makes the
   missing-codes refusal the **one** refusal that does not end the pending session. The
   second-factor page needs the number; the sign-in controller needs to tell that refusal
   from every other one.

## Options

**A — a new published contract for recovery routing.** A `ChoosesRecoveryRoute` interface
beside the existing one. Rejected: two contracts answering "where does this pending session
go" is two things to keep in step, and a controller would have to ask both and reconcile
them. The whole reason `ChoosesSecondFactor` exists is that three callers needed one answer.

**B — let the application work it out.** Expose the unused-code count through
`VerifiesRecoveryCodes` and let `SignInController` decide the destination. Rejected on
AGENTS.md rule 16: which screen somebody sees when their only factor is unusable is an
access decision, and an application that composes it from two answers will compose it
differently from the next application. It also puts the "offer a link only where it works"
rule in a Blade template.

**C — three additions to the existing contract (recommended, and accepted).** One new
destination slug and two new questions, answered by the class that already answers the other
five.

**D — change `CompletesSignIn::complete()` to return an outcome rather than a bool**, so the
controller learns *why* a sign-in was refused. Rejected, and worth recording: decision 0022
says a refusal carries no reason because "a reason handed to the caller is a reason a
template will eventually render", and that reasoning still holds. Under option C the
controller asks a server-side **fact** — how many unused codes this session's account holds
— rather than being handed a refusal reason, and `complete()` keeps its bool.

## Recommendation: C, under these bounds

1. **One new slug: `DESTINATION_RECOVERY = 'recovery'`.** It replaces
   `DESTINATION_UNAVAILABLE` in exactly one row of the table — a passkey-only account on an
   installation with passkeys off — and only when the account holds at least one unused code.
   `DESTINATION_WRONG_HOST` keeps its own page unchanged and gains a link, because somebody
   on the wrong host can still fix that by opening the right one and should not spend a code
   to avoid the trip.
2. **`offersRecovery(): bool`** — true when the account holds a confirmed factor of either
   kind **and** at least one unused code. The confirmed-factor half matters: an account with
   codes and no factor belongs on the enrolment screen, and a recovery code must never stand
   in for enrolment. `RecoveryCodes::verify()` enforces the same rule on the server, so this
   is a question about what to render and never the enforcement.
3. **`recoveryCodesRemaining(): ?int`** — `null` unless this pending session has passed a
   second factor **and** matches the identity's credential version (decision 0023 section 7);
   otherwise the number of unused codes. `null` and not `0` for a session that has not earned
   it, because `0` is a fact about the account and a password alone does not entitle anybody
   to it — and because a stale session must answer `null`, so that a caller cannot read a
   reset account's empty code set as "go back and create some".
4. **Every method keeps the existing rules.** No identity parameter anywhere; the account is
   read from the pending state, inside its window; with no pending session the answers are
   the established ones (`DESTINATION_ENROL_TOTP`, `false`, `null`).
5. **The unrecognised-slug rule is unchanged and is what makes this safe.** The contract
   already says a caller must refuse a slug it does not know and never default it into
   another destination, and `SignInController`, `TotpController`, `PasskeyController` and the
   new `RecoveryController` each carry that arm. An application that has not been updated
   sends somebody to the sign-in screen rather than to a wrong screen.
6. **"May I replace my codes" is deliberately not here.** It goes on the new contract
   `VerifiesRecoveryCodes::mayReplace()`, because it is a question about an operation on
   recovery codes and not about where a session lands. A new contract is not a change to one
   and needs no proposal.

## Impact on security

Positive on balance, with bounded risks.

- It removes a dead end that currently requires an operator, which is the point.
- `offersRecovery()` and `recoveryCodesRemaining()` are the only new facts crossing the
  boundary, and neither is a capability: the server enforces the rules they describe.
  `SignInSession::complete()` refuses with zero codes whatever a page says;
  `RecoveryCodes::createCodes()` re-checks the pass and the replacement rule under a lock;
  and `RecoveryCodes::verify()` re-checks the confirmed-factor rule. Hiding a button is not
  access control (AGENTS.md rule 16) and nothing here relies on it.
- `recoveryCodesRemaining()` answering `null` before a factor has passed is what keeps it
  from being an account-state oracle for somebody who only holds a password. Answering
  `null` for a stale session is what keeps a reset account from being read as one that merely
  needs new codes.
- The one new refusal path — Continue refused for missing codes, which does **not** end the
  session — is narrower than it looks: the session it preserves has already passed a second
  factor and matches the current credential version, and the only thing it can reach is the
  create-codes POST, which has its own locked checks.
- One measured cost of answering `offersRecovery()` on a refused code page: the refused
  `POST /sign-in/totp` now reads `identity_totp` twice rather than once — the attempt, and
  the page deciding whether to offer the link. The second read runs identically on every
  refusal path and looks at nothing the attempt did, so the equal-cost property the
  enumeration tests assert is unchanged; `TotpCostTest` pins the number at two and says why.

## Impact on upgrades

- **Breaking for an application that implements `ChoosesSecondFactor` itself**: two new
  methods. Nothing in the repository does; the shipped `SecondFactorLanding` answers all
  three. An application that only *calls* the contract keeps working, because the new slug
  lands in its existing default arm.
- No column, no route and no view in an application changes unless it wants the new screens.
- The slug set stays strings rather than an enum, for the reason the contract already gives:
  an enum in `Core\Enums` is a frozen published vocabulary, and this set has now grown twice.
