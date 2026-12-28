<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use OpenTibbStack\Core\Audit\ActingIdentity;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\CompletesSignIn;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\DriverDiagnosis;
use OpenTibbStack\Core\Models\Landlord\Identity;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Throwable;

/**
 * The one class in OTS that may call Laravel's guard (Phase 2 deliverable 5,
 * decisions 0004, 0016, 0021 and 0022, task T14).
 *
 * The implementation behind {@see CompletesSignIn}, and the owner of sign-out.
 * Tasks T9, T12 and T13 each said in terms that nothing calls `Auth::login()`
 * before task T14; this is that task, and this is that call.
 *
 * ## Two ways in, one class
 *
 * {@see complete()} finishes a central sign-in from a pending second-factor
 * session (task T14). {@see completeFromHandoff()} signs somebody in **on a
 * practice host** against a handoff token (task T10, decision 0024 section 10).
 * They share nothing but this class and the guard call, and that sharing is the
 * point: the boundary decision 0022 section 1 draws is one file, and a second
 * host is not a reason for a second file. The handoff's own machinery —
 * admitting the pairing, finding the row, the one hash comparison, the
 * conditional `UPDATE` — is {@see HandoffAdmission}'s and
 * {@see HandoffTokens}', neither of which knows this class exists.
 *
 * ## The boundary, and what enforces it
 *
 * Decision 0022 section 1: no other class in the packages' sources or
 * `skeleton/app` may name the `Auth` facade, the `auth()` helper, the `auth`
 * container binding, a guard contract as a type, or `login()`, `loginUsingId()`,
 * `onceUsingId()` or `setUser()` on any receiver.
 * `skeleton/tests/Architecture/GuardCallBoundaryTest.php` scans for each of
 * those and fails the check command on a second file, in the shape decision 0021
 * section 2 set for the WebAuthn library.
 *
 * The guard is reached through the facade rather than injected, and that is the
 * point: a constructor parameter would make `CoreServiceProvider` name the guard
 * to fill it, and the provider is inside the scanned tree, so the one-file
 * allow-list would have become a two-file one for no gain.
 *
 * ## What `complete()` re-reads, and why
 *
 * The pending state carries an identity id and two marks, and nothing else: a
 * session is client-held state and what it says about an account is a claim
 * rather than a fact (AGENTS.md rule 17). So at the moment the guard is called
 * this re-reads the row and re-checks everything that could have changed since
 * the password was accepted — the row may have been deleted, its password taken
 * away or its last factor removed, and the window is ten minutes wide.
 *
 * Seven refusals, one answer:
 *
 *  - no pending session, or a stale one — {@see PendingSecondFactor::activeIdentityId()};
 *  - no pass, an expired pass, or a pass earned by another identity —
 *    {@see PendingSecondFactor::secondFactorVerifiedAt()} applies all three
 *    (decision 0021 section 6), and the raw session keys are never read here;
 *  - an identity row that is gone, or whose password is now null;
 *  - an identity that no longer holds a confirmed factor of either kind;
 *  - an account type that may not sign in — {@see MaySignIn}, the one place that
 *    rule lives (decision 0020's rule for coders);
 *  - a pending session opened **before** this account's credentials changed —
 *    {@see CredentialVersion}, compared under a lock on the identity row inside
 *    the same transaction as the audit entry (task T14 PR B, decision 0023
 *    section 7);
 *  - an identity holding **no unused recovery code** (decision 0023 section 4),
 *    which is the one refusal here that leaves the session standing.
 *
 * ## Six of the seven end the session, here
 *
 * A refusal leaves a **pass** in the session, and a pass is what decision 0021
 * section 6 permits enrolling a further factor on, so a refused session left
 * standing is a session that can still add one. {@see refused()} therefore ends
 * and audits it, and the caller no longer does. The exception is the
 * missing-codes refusal: that person has proved everything the platform asked
 * for, the create-codes POST is waiting for them on the second-factor page, and
 * ending their session would be the wrong answer to the only refusal they can act
 * on.
 *
 * The order the two new checks are made in is load bearing, and it is the reason
 * the caller cannot be trusted to tell them apart: an operator reset deletes the
 * recovery codes **and** raises the version, so a session stale by a reset also
 * has no codes. Checked the other way round it would be read as one that merely
 * needs new codes, and kept alive.
 *
 * A null password is not a theoretical case. `identities.password` is nullable
 * for an account that has been invited and has not set one, and task T14's
 * operator reset takes the password away in the same transaction as the factors,
 * so an operator who resets an account while that person holds a passed factor
 * must not find the sign-in completing anyway.
 *
 * ## Audit, and the order against the guard
 *
 * `identity.signed_in` is written **before** `Auth::login()` and the guard is
 * never reached if it fails: a landlord database that cannot be written leaves
 * nobody signed in and the person is told the platform is unavailable
 * ({@see SignInUnavailable}), which is task T9's shape for an accepted password.
 * The residual is stated rather than hidden: if the guard itself threw after the
 * entry committed, the log would hold an entry for a sign-in that did not
 * happen. That is the direction to fail in — an entry with no session, never a
 * session with no entry.
 *
 * `writeTolerantly()` is deliberately not used: that allow-list is
 * `ots:migrate-landlord` alone and `TolerantAuditWriteAllowlistTest` fails if a
 * second caller appears.
 *
 * The actor on both of this class's entries is the **account**, carried by
 * {@see ActingIdentity} because the guard cannot say at either moment, with
 * `actor_id` the row id and `actor_label` the string `identity:<id>` and never
 * an address (decision 0022 sections 2 and 3). A sign-out that ends a session
 * which was only ever *pending* keeps the `system` actor: a verified password is
 * not a signed-in person, and nothing else in Phase 2 attributes a password step
 * to an account.
 *
 * No address, no code, no credential id and no label reaches an entry, in any
 * column: `subject_id` is the row id and `tenant_id` is null, because an
 * identity belongs to the platform and not to a practice.
 *
 * ## Ending sessions (task T17)
 *
 * Three ways out, and they are not the same act:
 *
 *  - {@see signOut()} ends **this** session, on this host. It is what a new
 *    sign-in attempt, `HandsOffToTenant::leave()` and an exchange that found
 *    somebody else signed in each call, and it raises nothing.
 *  - {@see endSession()} ends this session because the **platform** refuses to
 *    carry it on — an idle or absolute deadline, a credential version that no
 *    longer matches, or no stamp at all. Called by
 *    {@see EnforceSessionLifetime}.
 *  - {@see signOutEverywhere()} ends every session of the account, on every host
 *    and every device, by raising `identities.credential_version`. It is what
 *    `POST /sign-out` does, and the only sign-out control a person is offered
 *    (decision 0026 sections 3 and 11).
 *
 * Each session a signed-in person holds carries three stamps
 * ({@see SessionLifetime}), written here and compared by the gate on every later
 * request. That is also what makes `ots:set-identity-password` and
 * `ots:reset-identity-factors` retroactive: neither command changes, and both
 * already raise the column the stamp is compared against.
 *
 * ## The pass a sensitive action asks for (task T17 PR B)
 *
 * A central sign-in also records a {@see RecentFactor} pass, with the time the
 * factor was **checked** and not the time of the Continue press, and only for a
 * strong factor — a recovery code records nothing. That is the one source
 * `Identity\RequireRecentFactor` reads, so `ots.factor_at` and
 * `ots.factor_method` keep their single meaning, which is *which factor opened
 * this session* and is what the Phase 4 dashboard reads.
 *
 * {@see completeFromHandoff()} deliberately records none: it signs somebody in on
 * a **practice** host, and the gate is reachable only on a central host in this
 * release (decision 0026 section 13). Writing one there would be building the
 * journey Phase 5 owns.
 *
 * ## Sign-out ends the session before it touches the guard
 *
 * `SessionGuard::logout()` calls `user()` first, which resolves the account
 * through the user provider — a `SELECT` on the landlord database, run before
 * anything is cleared. A landlord that cannot be reached therefore throws *out
 * of the guard* and would leave a signed-in session standing, which is the one
 * outcome a sign-out must not have. So the id is captured first, the session is
 * invalidated second, and the guard is called third: by then the guard's own
 * session key has gone with everything else, so `user()` resolves nothing,
 * reaches no database and cannot throw for that reason.
 *
 * Internal (decision 0014 section 3).
 */
final class SignInSession implements CompletesSignIn
{
    /**
     * The audit actions this writes. Public because the tests, the audit viewer
     * (Phase 4) and the documentation all name them.
     */
    public const string AUDIT_ACTION_SIGNED_IN = 'identity.signed_in';

    public const string AUDIT_ACTION_SIGNED_OUT = 'identity.signed_out';

    /**
     * A handoff token exchanged on a practice host (task T10, decision 0024
     * section 10).
     *
     * A sign-in like any other, and a different action from
     * {@see AUDIT_ACTION_SIGNED_IN} on purpose: the two happen on different
     * hosts, prove different things and answer different questions in the
     * Phase 4 viewer. This is the only identity action in Phase 2 whose entries
     * carry a `tenant_id`.
     */
    public const string AUDIT_ACTION_HANDOFF = 'identity.handoff_exchanged';

    /**
     * A session the **platform** ended rather than the person (task T17,
     * decision 0026 section 12).
     *
     * One action with four causes and not four actions: it is one fact about one
     * session, reached four ways, and {@see AUDIT_ACTION_SIGNED_OUT} keeps its
     * meaning — a person asked. The cause is a constant in the context, which
     * `Audit\AuditContext` would refuse to let hold a key, a password, a secret
     * or a token; no version number, no deadline and no stamp value goes with it.
     */
    public const string AUDIT_ACTION_SESSION_ENDED = 'identity.session_ended';

    /**
     * Every session of one account ended at once (task T17).
     *
     * Written while the person is still signed in, so `Audit\ActorResolver`
     * resolves them from the guard and nothing is pinned — decision 0024 section
     * 10's rule: a pin that was not needed is a pin somebody copies to a place
     * where it is wrong.
     */
    public const string AUDIT_ACTION_SESSIONS_REVOKED = 'identity.sessions_revoked';

    /**
     * The four causes {@see AUDIT_ACTION_SESSION_ENDED} carries.
     */
    public const string CAUSE_IDLE = 'idle';

    public const string CAUSE_ABSOLUTE = 'absolute';

    public const string CAUSE_CREDENTIAL_VERSION = 'credential_version';

    public const string CAUSE_UNSTAMPED = 'unstamped';

    /**
     * The context key the cause is written under.
     */
    public const string CAUSE_CONTEXT_KEY = 'cause';

    /**
     * The audit subject type: the same row `CreateIdentity` writes about.
     */
    public const string AUDIT_SUBJECT = 'identity';

    public function __construct(
        private readonly WritesAudit $audit,
        private readonly DatabaseManager $databaseManager,
        private readonly PendingSecondFactor $pending,
        private readonly SignableIdentity $signable,
        private readonly ActingIdentity $acting,
        private readonly CredentialVersion $version,
        private readonly RecoveryCodes $codes,
        private readonly HandoffAdmission $admission,
        private readonly HandoffTokens $tokens,
        private readonly SessionLifetime $lifetime,
        private readonly RecentFactor $recent,
        private readonly LoginGuard $guard,
        private readonly KnownBrowsers $browsers,
    ) {}

    /**
     * {@inheritDoc}
     *
     * @throws SignInUnavailable when the sign-in could not be audited, in which
     *                           case nobody was signed in.
     */
    public function complete(): bool
    {
        $identityId = $this->pending->activeIdentityId();

        if ($identityId === null) {
            // Nothing pending, or a stale window. There is no session to end and
            // nothing to audit the end of.
            return false;
        }

        // The pass, read only through the one reader: it applies the window, and
        // it answers null for a pass earned by another identity, which is what
        // decision 0021 section 6 binds enrolment to.
        //
        // The value is kept rather than only tested, because task T17 PR B needs
        // the time the factor was **checked**: this method runs when somebody
        // presses Continue, which may be ten minutes later, and a recency window
        // stamped with the press would hand a fresh five minutes to a proof that
        // is already stale.
        $passedAt = $this->pending->secondFactorVerifiedAt();

        if ($passedAt === null) {
            return $this->refused();
        }

        $method = $this->pending->secondFactorMethod();

        if ($method === null) {
            return $this->refused();
        }

        // Read before anything clears the pending state: `completed()` throws this
        // key away with the rest of it, and the ladder cannot be worked out
        // afterwards — the shared one is keyed by a derivation of an address this
        // session no longer holds (task T18, decision 0027).
        $ladder = $this->pending->ladder();

        $identity = $this->identityFor($identityId);

        if (! $identity instanceof Identity) {
            return $this->refused();
        }

        if (! $this->stillSignable($identity)) {
            return $this->refused();
        }

        // The credential version, the unused-code count and the audit entry, in
        // one transaction under a lock on the identity row. Three answers, and
        // the middle one is the only refusal in this method that leaves the
        // session standing.
        $stampedVersion = $this->audited($identity, $identityId, $method);

        if ($stampedVersion === false) {
            return $this->refused();
        }

        if ($stampedVersion === null) {
            // No unused recovery code. The session, and the pass it holds, stay
            // exactly as they were: this is the one refusal the person can act
            // on, and the create-codes POST is waiting for them on the
            // second-factor page. Ending the session here would be ending it for
            // somebody who has proved everything the platform asked for.
            return false;
        }

        Auth::login($identity);

        // After the guard, and only after it: the pass marks are what the two
        // keys below are copied from, and the guard keeps session data while it
        // rotates the id, so they are still there to copy.
        $this->pending->completed();

        // The three stamps this session will be judged by on every later request,
        // on this host and on every practice host it hands off to (task T17,
        // decision 0026 sections 1 and 2). The version is the one read under the
        // lock inside `audited()` and never a later read.
        $this->lifetime->stamp($stampedVersion);

        // And the pass a sensitive action asks for, at the time the factor was
        // checked (task T17 PR B, decision 0026 section 13). A recovery code
        // writes nothing: {@see RecentFactor::record()} refuses every method
        // outside its strong pair, so an account that got back in with a code must
        // present a real factor before it may act. This is the **only** place a
        // sign-in records one, so the gate has a single source of truth and never
        // reads `ots.factor_*`.
        $this->recent->record($identityId, $method, $passedAt);

        // Login protection, after everything that decides the sign-in (task T18,
        // decision 0027). Both are courtesies to somebody who has just proved who
        // they are, and neither may refuse a sign-in that has already been
        // audited, so both swallow their own failures.
        //
        // The ladder is cleared here and **only** here: a correct password does
        // not clear one, because somebody holding a password who never presses
        // Continue is still making attempts. The one that is cleared is the one
        // this sign-in was charged against, which is why it was remembered on the
        // server.
        if ($ladder !== null) {
            $this->guard->clearPasswordLadder($ladder);
        }

        // And this browser is remembered for this account, so that a stranger
        // filling the shared ladder cannot keep this machine out tomorrow. It
        // buys a separate ladder and nothing else: never a factor, never the
        // password, never the shared second-factor counter.
        $this->browsers->remember($identityId);

        return true;
    }

    /**
     * Sign somebody in on a practice host, against a handoff token (Phase 2
     * deliverable 3, decision 0024 section 10, task T10).
     *
     * The second place in OTS that calls the guard, and it is in this class for
     * the two reasons decision 0022 gives: section 1 lets exactly one class reach
     * the guard, and section 3 lets exactly one class pin an audit actor — and
     * the entry below is written at an instant when nobody is signed in, so it
     * has to be pinned or it would be a `system` entry for the thing a person
     * did.
     *
     * Everything about the token itself — finding the row, the one hash
     * comparison, the conditional `UPDATE` — belongs to {@see HandoffTokens},
     * which knows nothing about this class. What is here is the order.
     *
     * ## Inside the transaction, and in this order
     *
     *  1. the identity row, locked (inside {@see HandoffAdmission}, which reads
     *     the credential version under `FOR UPDATE` first);
     *  2. the rest of the admission: the account may sign in, holds a password
     *     and a confirmed factor, belongs to this practice, and the practice
     *     serves requests;
     *  3. the spend, whose affected-row count is what makes the token single
     *     use and what refuses a spent or an expired one;
     *  4. the audit entry, pinned to the arriving account, carrying the
     *     practice.
     *
     * One transaction, so the spend and the entry cannot land apart, and the
     * entry is written **before** the guard so that an unwritable landlord
     * leaves nobody signed in — task T9's shape for an accepted credential.
     *
     * ## After the commit, and in this order
     *
     *  5. a session already signed in **as somebody else** on this host is ended
     *     and audited, through {@see signOut()}. It is after the commit and never
     *     inside it, because that sign-out writes its own entry and nesting it in
     *     a transaction that might roll back would throw the entry away with it —
     *     decision 0023's reason for calling {@see refused()} only once the
     *     transaction has closed. A session already signed in as the **same**
     *     person is left alone: nothing ended, the guard moves it.
     *  6. the factor time and method the token carried are planted on this
     *     host's session, through {@see PendingSecondFactor}, the only class that
     *     may touch those keys. After the sign-out, because invalidating a
     *     session would wipe them.
     *  7. the guard, which rotates the session id (`SessionGuard::updateSession()`
     *     calls `migrate(true)`).
     *
     * The residual is the one decision 0023 section 7 already records for
     * `complete()`, and it is the same window: a reset that commits between the
     * commit here and `Auth::login()` still signs somebody in. Task T17 narrows
     * it rather than closing it (decision 0026 section 2): the session is stamped
     * with the version the admission compared under the lock, so such a sign-in
     * survives exactly one response and `Identity\EnforceSessionLifetime` ends it
     * on the next request on this host. Closing it entirely still means holding a
     * landlord transaction open across a session write.
     *
     * @param  HandoffToken  $row  The row {@see HandoffTokens::verify()} matched.
     *                             Never built from input.
     * @param  Identity  $identity  The row the token names, read fresh from the
     *                              landlord database by the caller.
     * @param  Tenant  $tenant  The practice this host resolved to, which the
     *                          caller has already checked is the one the token
     *                          names.
     * @return bool True when somebody is now signed in on this host.
     *
     * @throws SignInUnavailable when the exchange could not be audited, in which
     *                           case the token was not spent and nobody was
     *                           signed in.
     */
    public function completeFromHandoff(HandoffToken $row, Identity $identity, Tenant $tenant): bool
    {
        $identityId = $identity->getKey();
        $tenantId = $tenant->getKey();

        if (! is_int($identityId) || ! is_int($tenantId)) {
            return false;
        }

        // The absolute deadline's origin, which the token carried from the
        // central sign-in (task T17, decision 0026 section 7). Asked **before**
        // the transaction, so a token that cannot say when its session began is
        // refused rather than spent: signing somebody in and ending them on their
        // next request would spend a single-use token for a session that never
        // worked. A row written by a release before that column existed answers
        // null here.
        $startedAt = $row->sessionStartedAtTimestamp();

        if ($startedAt === null) {
            return false;
        }

        if (! $this->auditedHandoff($row, $identity, $tenant, $identityId, $tenantId)) {
            return false;
        }

        // After the commit. A different person's session on this host is ended
        // and audited before the new one begins; the same person's is not,
        // because the guard moves it rather than ending it.
        $standing = $this->signedInIdentityId();

        if ($standing !== null && $standing !== $identityId) {
            $this->signOut();
        }

        // Before the guard and after any sign-out: `invalidate()` would have
        // wiped these, and `Auth::login()` keeps session data while it rotates
        // the id.
        $this->pending->adoptFactorPass(
            $row->factor_at?->getTimestamp(),
            $row->factor_method,
        );

        // The same three stamps a central sign-in writes, from the two values the
        // token row carried rather than from this host's clock: the absolute
        // deadline keeps counting from the central sign-in, so entering a practice
        // never buys more of it, and the credential version is the number
        // `HandoffAdmission` has just compared under the lock.
        $this->lifetime->adopt($startedAt, $row->credential_version);

        Auth::login($identity);

        return true;
    }

    /**
     * End whatever this session held, having audited it.
     *
     * Safe to call when it held nothing, and safe to call when the landlord
     * database cannot be reached: see the class docblock for the order and why
     * it is that way round.
     */
    public function signOut(): void
    {
        // Session state only, no query: this is what a session that never got
        // past its password holds.
        $pendingId = $this->pending->identityId();

        // May reach the database, and answers null rather than throwing if it
        // cannot.
        $signedInId = $this->signedInIdentityId();

        // Before the guard, deliberately. invalidate() flushes the guard's own
        // session key with everything else, which is what actually ends the
        // session, so a throw from the guard below cannot leave a signed-in
        // session standing.
        $this->pending->end();
        $this->forgetGuard();

        $identityId = $signedInId ?? $pendingId;

        if ($identityId === null) {
            // Nothing was signed in and nothing was pending. Not an error, and
            // not something to answer differently about: whether a session
            // existed is not a stranger's business.
            return;
        }

        // Only ever pending: a verified password is not a signed-in person, so
        // the actor stays `system` and `subject_id` names the identity, exactly
        // as task T9 wrote it.
        $this->auditEnd(
            self::AUDIT_ACTION_SIGNED_OUT,
            $identityId,
            $signedInId,
            context: null,
        );
    }

    /**
     * End a session the **platform** is refusing to carry on with (Phase 2
     * deliverable 13, decision 0026 sections 5 and 12, task T17).
     *
     * Called by {@see EnforceSessionLifetime} and by nothing else, for a session
     * that is signed in and has failed one of its four checks.
     *
     * It is {@see signOut()}'s order, for {@see signOut()}'s reason — the session
     * is ended before the guard is touched, so an unreachable landlord cannot
     * leave a refused session standing — with one difference: the entry says the
     * platform ended it, and which of the four causes it was.
     *
     * **A session nobody returns to writes nothing.** The causes are noticed on
     * the next request; with no next request the Redis key expires at
     * `session.lifetime` and nothing runs. The log therefore answers "this session
     * was ended by the platform", never "every session that ever lapsed" —
     * decision 0026 section 12 states it rather than hiding it.
     *
     * @param  string  $cause  One of the four `CAUSE_*` constants, decided on the
     *                         server. Never a value from a request.
     */
    public function endSession(string $cause): void
    {
        $signedInId = $this->signedInIdentityId();

        $this->pending->end();
        $this->forgetGuard();

        if ($signedInId === null) {
            // Nothing was signed in, so there is no session this method is about.
            // The gate does not call it in that state; a caller that did gets no
            // entry rather than an entry about nobody.
            return;
        }

        $this->auditEnd(
            self::AUDIT_ACTION_SESSION_ENDED,
            $signedInId,
            $signedInId,
            context: [self::CAUSE_CONTEXT_KEY => $cause],
        );
    }

    /**
     * End every session this account holds, on every host, and then this one
     * (Phase 2 deliverable 13, decision 0026 sections 3 and 11, task T17).
     *
     * This is what `POST /sign-out` does, and the only control there is: signing
     * out ends every practice session and every other device, because one person
     * with one account pressing one button meant all of them.
     *
     * ## How a session on another host is reached
     *
     * By raising `identities.credential_version`. Every signed-in session carries
     * the number it was opened against, and {@see EnforceSessionLifetime} compares
     * it against the identity row the guard loads anyway — so the next request any
     * of them makes, on any host, ends that session. It also refuses a pending
     * sign-in and an unspent handoff token, through the comparisons
     * {@see CredentialVersion} and {@see HandoffAdmission} already make, which is
     * correct: a half-finished sign-in holding a verified password and a minted
     * token nobody has spent are exactly what this button means to revoke.
     *
     * ## The version is raised only for a session that is signed in
     *
     * A **pending** session must never raise it. Somebody who knows only the
     * password could otherwise sign the owner out of every practice and every
     * device, which turns a stolen password into a denial of service against the
     * person whose account it is. Such a session ends here locally, with the
     * `system` actor {@see signOut()} gives it.
     *
     * And only when the asking session's **stamp still matches the row**: a
     * session whose number is already behind has been revoked by something else,
     * so there is nothing of its account's left for it to end, and an unstamped
     * session cannot prove which release it belongs to. Both end locally, and the
     * gate ends every sibling of theirs on its own next request in any case.
     *
     * ## "Cannot tell" is not "nobody"
     *
     * The guard resolves the account through the user provider, which is a query
     * on the landlord database, so an unreachable landlord throws out of it rather
     * than answering null. {@see signedInIdentityId()} turns that into a null for
     * its other callers, which is right for them — an audited write and a
     * sign-out must not become a 500 because a lookup failed — and wrong here: a
     * null read as "nobody was signed in" would answer **true** and tell somebody
     * every session of theirs had been ended when none had. So this method
     * resolves the account itself, through {@see resolveSignedInIdentity()}, which
     * keeps the three cases apart.
     *
     * ## The asking session always ends
     *
     * Whatever happens to the transaction, and whatever the lookup answered. A
     * sign-out that left the asking session standing because the landlord
     * database was unreachable would be task T14's one forbidden outcome —
     * "refusing to sign somebody out because the audit log is unreachable would
     * leave a verified session open" — so the local end is in a `finally`.
     *
     * @return bool True when there was nothing to revoke — nobody signed in, or a
     *              session that was only ever pending — or when it was revoked.
     *              False when somebody **was** signed in and their other sessions
     *              could not be ended, and when it could not be read whether
     *              anybody was. Both are what the screen turns into one sentence:
     *              other sessions may still be open.
     */
    public function signOutEverywhere(): bool
    {
        $signedIn = $this->resolveSignedInIdentity();

        try {
            if ($signedIn === false) {
                // The account could not be read. Reported by the resolver above,
                // and answered as a failure rather than as "nobody".
                return false;
            }

            if ($signedIn === null) {
                return true;
            }

            return $this->revokeEverySession($signedIn);
        } finally {
            $this->signOut();
        }
    }

    /**
     * The signed-in identity's id, or null when nobody is signed in.
     *
     * Read here and nowhere else, because reading it means asking the guard.
     * `OpenTibbStack\Core\Audit\ActorResolver` is handed this as a closure
     * so that `CoreServiceProvider` does not have to name the guard to wire it,
     * which would break the one-file allow-list this class exists behind
     * (decision 0022 section 3).
     *
     * It answers null rather than throwing when the lookup fails. The guard
     * resolves the account through the user provider, which is a query on the
     * landlord database, and an unreachable landlord must not turn an audited
     * write or a sign-out into a 500 — the write itself is on the same
     * connection and will fail honestly a moment later.
     */
    public function signedInIdentityId(): ?int
    {
        try {
            $id = Auth::id();
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        return is_int($id) ? $id : null;
    }

    /**
     * The signed-in identity's id, telling a failed lookup from an empty one
     * (task T17).
     *
     * {@see signedInIdentityId()} deliberately answers null for both, because its
     * callers — an audited write and a sign-out — must not turn an unreachable
     * landlord into a 500, and for them the two cases lead to the same place.
     * Two callers need them apart. {@see signOutEverywhere()} has to tell somebody
     * whether their other sessions were ended, and "I could not look" is not
     * "there were none". {@see ReAuthentication} has to answer a correct code
     * honestly, and reading a failed lookup as "nobody is signed in" would tell
     * somebody their code was wrong when it was right — so it is public from task
     * T17 PR B, which is also the task that gave this class the second caller.
     * It is still the only class in OTS that may reach the guard (decision 0022
     * section 1).
     *
     * The exception is reported here and not re-thrown, in the shape the rest of
     * this class reports a database failure: a `QueryException` as its diagnosis,
     * because the message carries the database host, port and name whatever the
     * masking option says, and anything else as itself.
     *
     * @return int|false|null The id; null when nobody is signed in; false when the
     *                        lookup failed.
     */
    public function resolveSignedInIdentity(): int|false|null
    {
        try {
            $id = Auth::id();
        } catch (QueryException $exception) {
            report(DriverDiagnosis::of($exception));

            return false;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }

        return is_int($id) ? $id : null;
    }

    /**
     * The identity row, read fresh from the landlord database.
     */
    private function identityFor(int $identityId): ?Identity
    {
        $identity = Identity::query()->whereKey($identityId)->first();

        return $identity instanceof Identity ? $identity : null;
    }

    /**
     * Whether this row may still be signed in, at the moment the guard would be
     * called.
     *
     * Three facts the pending state cannot vouch for, because it was written up
     * to ten minutes ago: the password may have been taken away, the last
     * factor may have been removed, and the account type may not sign in at
     * all.
     *
     * The three moved to {@see SignableIdentity} in task T10, unchanged and in
     * the same order. They had to: the handoff asks the same question at a
     * second moment, on a practice host, with no pending session in sight, and a
     * second copy of three conditions is how two moments start disagreeing about
     * who may sign in.
     */
    private function stillSignable(Identity $identity): bool
    {
        return $this->signable->permits($identity);
    }

    /**
     * End this refused attempt, and answer false.
     *
     * Every refusal but the missing-codes one ends the pending session here
     * rather than leaving it to the caller (decision 0023 section 4). It is not a
     * courtesy: a refusal leaves a **pass** in the session, and a pass is what
     * decision 0021 section 6 permits enrolling a further factor on, so a refused
     * session left standing is a session that can still add one. Task T14's PR A
     * had the controller do this; one place is better, because the controller
     * cannot tell the refusals apart and must not learn to.
     *
     * Called only after the transaction below has closed (never inside it): the
     * sign-out writes its own audit entry, and nesting that inside a transaction
     * that is about to be rolled back would throw the entry away with it.
     *
     * The return type exists so a caller reads `return $this->refused()` and
     * cannot forget to refuse.
     */
    private function refused(): bool
    {
        $this->signOut();

        return false;
    }

    /**
     * Record the sign-in, or refuse it, under a lock on the identity row.
     *
     * Before the guard, so a failure leaves nobody signed in. One transaction
     * rather than task T14 PR A's bare `INSERT`, because two facts now have to be
     * true at the instant the entry is written and both are read off rows another
     * request can move:
     *
     *  - the **credential version** still matches what this session recorded, so
     *    an operator's password change or factor reset is retroactive across the
     *    ten-minute window rather than effective only from the next sign-in
     *    (decision 0023 section 7);
     *  - the identity holds **at least one unused recovery code** (decision 0023
     *    section 4). MFA is mandatory for the two account types that may sign in,
     *    and a lost phone must not be a permanent lockout, so the codes are part
     *    of enrolment rather than an optional extra somebody declines once.
     *
     * Checked in that order, deliberately: a session that is stale **and** has no
     * codes — which is every session an operator reset touches, because a reset
     * deletes the codes too — must be refused as stale and ended, not read as one
     * that merely needs new codes and kept alive.
     *
     * @return int|false|null The credential version read **under the lock**:
     *                        audited, the guard may be called, and this is the
     *                        only number the session may be stamped with (task
     *                        T17, decision 0026 section 2). False: refused, and
     *                        the caller ends the session. Null: no unused
     *                        recovery code, and the caller leaves the session
     *                        alone.
     *
     * @throws SignInUnavailable
     */
    private function audited(Identity $identity, int $identityId, string $method): int|false|null
    {
        try {
            return $this->landlord()->transaction(function () use ($identityId, $method): int|false|null {
                // The identity row first, before anything else is read (decision
                // 0023 section 6): one lock order across the whole identity path.
                $version = $this->version->pendingVersionLocked($identityId);

                if ($version === null) {
                    return false;
                }

                if ($this->codes->unusedCount($identityId) < 1) {
                    return null;
                }

                $this->acting->whileActingAs($identityId, function () use ($identityId, $method): void {
                    $this->audit->write(
                        action: self::AUDIT_ACTION_SIGNED_IN,
                        subjectType: self::AUDIT_SUBJECT,
                        subjectId: (string) $identityId,
                        context: ['second_factor' => $method],
                    );
                });

                return $version;
            });
        } catch (QueryException $exception) {
            report(DriverDiagnosis::of($exception));

            throw SignInUnavailable::auditFailed();
        } catch (Throwable $exception) {
            report($exception);

            throw SignInUnavailable::auditFailed();
        }
    }

    /**
     * Admit, spend and audit a handoff token, in one transaction (task T10).
     *
     * Before the guard, so a failure leaves nobody signed in and nothing spent.
     * The order inside is the one {@see completeFromHandoff()} sets out, and the
     * identity row is locked first by {@see HandoffAdmission::permitsExchange()}
     * (decision 0023 section 6).
     *
     * @throws SignInUnavailable
     */
    private function auditedHandoff(
        HandoffToken $row,
        Identity $identity,
        Tenant $tenant,
        int $identityId,
        int $tenantId,
    ): bool {
        try {
            return $this->landlord()->transaction(function () use (
                $row,
                $identity,
                $tenant,
                $identityId,
                $tenantId,
            ): bool {
                if (! $this->admission->permitsExchange($identity, $tenant, $row->credential_version)) {
                    return false;
                }

                if (! $this->tokens->spend($row)) {
                    // Spent between the lookup and here, expired between them, or
                    // raced by another request that got there first. Nothing was
                    // written and nothing is audited.
                    return false;
                }

                $this->acting->whileActingAs($identityId, function () use ($identityId, $tenantId, $row): void {
                    $this->audit->write(
                        action: self::AUDIT_ACTION_HANDOFF,
                        subjectType: self::AUDIT_SUBJECT,
                        subjectId: (string) $identityId,
                        tenantId: $tenantId,
                        // Which kind of factor the central sign-in passed, and
                        // nothing else. No token, no selector, no handle, no
                        // subdomain and no practice name (AGENTS.md rules 11 and
                        // 12, decision 0015).
                        context: ['second_factor' => $row->factor_method ?? 'unknown'],
                    );
                });

                return true;
            });
        } catch (QueryException $exception) {
            report(DriverDiagnosis::of($exception));

            throw SignInUnavailable::auditFailed();
        } catch (Throwable $exception) {
            report($exception);

            throw SignInUnavailable::auditFailed();
        }
    }

    private function landlord(): Connection
    {
        return $this->databaseManager->connection(LandlordMigrations::CONNECTION);
    }

    /**
     * Let go of the guard, having already thrown the session away.
     *
     * Shared by {@see signOut()} and {@see endSession()}, which both end the
     * session **before** this runs: by now the guard's own session key has gone
     * with everything else, so `user()` resolves nobody and reaches no database.
     */
    private function forgetGuard(): void
    {
        try {
            Auth::logout();
        } catch (Throwable $exception) {
            // Nothing here reaches the database any more — the session key is
            // gone, so the guard resolves nobody — but a Logout listener in an
            // application can throw, and the session is already ended.
            report($exception);
        }
    }

    /**
     * The entry for a session that has just ended, under whichever actor the
     * caller has decided on.
     *
     * Written **after** the session is gone, which is the opposite order from a
     * sign-in and for the opposite reason: refusing to end a session because the
     * audit log is unreachable would leave a verified session open, which is the
     * worse failure. So every failure here is reported and swallowed.
     *
     * @param  int  $identityId  The row the entry is about.
     * @param  int|null  $actorId  The account to pin the entry to, or null to let
     *                             `Audit\ActorResolver` answer — which it does
     *                             with `system` for a session that was only ever
     *                             pending, because a verified password is not a
     *                             signed-in person (decision 0022 section 3).
     * @param  array<string, string>|null  $context
     */
    private function auditEnd(string $action, int $identityId, ?int $actorId, ?array $context): void
    {
        try {
            if ($actorId === null) {
                $this->writeEnd($action, $identityId, $context);

                return;
            }

            $this->acting->whileActingAs($actorId, function () use ($action, $identityId, $context): void {
                $this->writeEnd($action, $identityId, $context);
            });
        } catch (QueryException $exception) {
            // The entry is reported as its codes rather than as itself, for the
            // reason CreateIdentity gives.
            report(DriverDiagnosis::of($exception));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The write itself. One shape for a sign-out and for a platform-decided end,
     * so neither can drift into carrying a column the other does not.
     *
     * @param  array<string, string>|null  $context
     */
    private function writeEnd(string $action, int $identityId, ?array $context): void
    {
        $this->audit->write(
            action: $action,
            subjectType: self::AUDIT_SUBJECT,
            subjectId: (string) $identityId,
            tenantId: self::currentTenantId(),
            // The contract takes an array and never null: an entry with no
            // context carries an empty one, which `AuditLog` stores as nothing.
            context: $context ?? [],
        );
    }

    /**
     * Raise the credential version, having audited the revocation, in one
     * landlord transaction (task T17).
     *
     * The identity row is locked first, before anything that decides anything is
     * read or written (decision 0023 section 6): one lock order across the whole
     * identity path, and {@see CredentialVersion::lockedVersion()} is both that
     * lock and the read the stamp is compared against.
     *
     * The entry is written **before** the raise, inside the same transaction, so
     * that a landlord which cannot be written leaves every session standing
     * rather than revoking them with no record — task T9's shape for an act that
     * must be audited.
     *
     * The actor is not pinned: the person is still signed in at this instant, so
     * `Audit\ActorResolver` resolves them from the guard, and a pin that was not
     * needed is a pin somebody copies to a place where it is wrong (decision 0024
     * section 10). Under the test runner that entry carries the `cli` actor,
     * because the resolver checks the console ahead of the guard and the whole
     * suite runs with `runningInConsole()` true — a property of the runner and not
     * of the code, and the same one `identity.handoff_issued` already has.
     */
    private function revokeEverySession(int $identityId): bool
    {
        try {
            return $this->landlord()->transaction(function () use ($identityId): bool {
                $stored = $this->version->lockedVersion($identityId);

                if ($stored === null) {
                    // The identity row is gone. Nothing to raise, and every
                    // session of it already resolves nobody through the user
                    // provider.
                    return false;
                }

                if ($this->lifetime->version() !== $stored) {
                    // Already revoked by something else, or a session from before
                    // the stamps existed. Nothing of this account's is left for it
                    // to end, and the gate ends each of them on its own next
                    // request.
                    return true;
                }

                $this->audit->write(
                    action: self::AUDIT_ACTION_SESSIONS_REVOKED,
                    subjectType: self::AUDIT_SUBJECT,
                    subjectId: (string) $identityId,
                );

                $this->version->raise($identityId);

                return true;
            });
        } catch (QueryException $exception) {
            report(DriverDiagnosis::of($exception));

            return false;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * The practice this request is on, or null (task T10).
     *
     * Every task T14 sign-out entry had `tenant_id` null, because a sign-out
     * could only happen on a central host — there was nothing else to be on. The
     * handoff puts sessions on practice hosts, so a sign-out can now end a
     * session **inside** one, and an entry that did not say which practice would
     * be the one record of somebody leaving a practice that does not name it.
     *
     * Read from the tenant the request was resolved to (`Tenancy\ResolveTenant`,
     * from the host) and never from input (AGENTS.md rule 17). Null on a central
     * host, in a console command and in a queued job, which is what every
     * existing caller gets and why none of their entries change.
     */
    private static function currentTenantId(): ?int
    {
        if (! Tenant::checkCurrent()) {
            return null;
        }

        $key = Tenant::current()?->getKey();

        return is_int($key) ? $key : null;
    }
}
