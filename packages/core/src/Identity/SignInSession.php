<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use OpenTibbStack\Core\Audit\ActingIdentity;
use OpenTibbStack\Core\Contracts\CompletesSignIn;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\DriverDiagnosis;
use OpenTibbStack\Core\Models\Landlord\Identity;
use Throwable;

/**
 * The one class in OTS that may call Laravel's guard (Phase 2 deliverable 5,
 * decisions 0004, 0016, 0021 and 0022, task T14).
 *
 * The implementation behind {@see CompletesSignIn}, and the owner of sign-out.
 * Tasks T9, T12 and T13 each said in terms that nothing calls `Auth::login()`
 * before task T14; this is that task, and this is that call.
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
 * Five refusals, one answer:
 *
 *  - no pending session, or a stale one — {@see PendingSecondFactor::activeIdentityId()};
 *  - no pass, an expired pass, or a pass earned by another identity —
 *    {@see PendingSecondFactor::secondFactorVerifiedAt()} applies all three
 *    (decision 0021 section 6), and the raw session keys are never read here;
 *  - an identity row that is gone, or whose password is now null;
 *  - an identity that no longer holds a confirmed factor of either kind;
 *  - an account type that may not sign in — {@see MaySignIn}, the one place that
 *    rule lives (decision 0020's rule for coders).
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
     * The audit subject type: the same row `CreateIdentity` writes about.
     */
    public const string AUDIT_SUBJECT = 'identity';

    public function __construct(
        private readonly WritesAudit $audit,
        private readonly PendingSecondFactor $pending,
        private readonly SecondFactorEnrolment $factors,
        private readonly MaySignIn $maySignIn,
        private readonly ActingIdentity $acting,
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
            return false;
        }

        // The pass, read only through the one reader: it applies the window, and
        // it answers null for a pass earned by another identity, which is what
        // decision 0021 section 6 binds enrolment to.
        if ($this->pending->secondFactorVerifiedAt() === null) {
            return false;
        }

        $method = $this->pending->secondFactorMethod();

        if ($method === null) {
            return false;
        }

        $identity = $this->identityFor($identityId);

        if (! $identity instanceof Identity) {
            return false;
        }

        if (! $this->stillSignable($identity, $identityId)) {
            return false;
        }

        $this->audited($identity, $method);

        Auth::login($identity);

        // After the guard, and only after it: the pass marks are what the two
        // keys below are copied from, and the guard keeps session data while it
        // rotates the id, so they are still there to copy.
        $this->pending->completed();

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

        try {
            Auth::logout();
        } catch (Throwable $exception) {
            // Nothing here reaches the database any more — the session key is
            // gone, so the guard resolves nobody — but a Logout listener in an
            // application can throw, and the session is already ended.
            report($exception);
        }

        $identityId = $signedInId ?? $pendingId;

        if ($identityId === null) {
            // Nothing was signed in and nothing was pending. Not an error, and
            // not something to answer differently about: whether a session
            // existed is not a stranger's business.
            return;
        }

        try {
            if ($signedInId === null) {
                // Only ever pending: a verified password is not a signed-in
                // person, so the actor stays `system` and `subject_id` names the
                // identity, exactly as task T9 wrote it.
                $this->auditSignOut($identityId);
            } else {
                $this->acting->whileActingAs($signedInId, function () use ($identityId): void {
                    $this->auditSignOut($identityId);
                });
            }
        } catch (QueryException $exception) {
            // The session is already gone, and it is not coming back: refusing
            // to sign somebody out because the audit log is unreachable would
            // leave a verified session open, which is the worse failure. The
            // entry is reported as its codes rather than as itself, for the
            // reason CreateIdentity gives.
            report(DriverDiagnosis::of($exception));
        } catch (Throwable $exception) {
            report($exception);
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
     * factor may have been removed, and — read through the one place that rule
     * lives — the account type may not sign in at all.
     */
    private function stillSignable(Identity $identity, int $identityId): bool
    {
        $password = $identity->password;

        if (! is_string($password) || $password === '') {
            return false;
        }

        if (! $this->factors->holdsAConfirmedFactor($identityId)) {
            return false;
        }

        return $this->maySignIn->permits($identity);
    }

    /**
     * Record the sign-in, or refuse it.
     *
     * Before the guard, so a failure leaves nobody signed in. One `INSERT`, so
     * no transaction: there is nothing for it to be atomic with, and a
     * transaction around a single statement would say there was.
     *
     * @throws SignInUnavailable
     */
    private function audited(Identity $identity, string $method): void
    {
        $identityId = $identity->id;

        try {
            $this->acting->whileActingAs($identityId, function () use ($identityId, $method): void {
                $this->audit->write(
                    action: self::AUDIT_ACTION_SIGNED_IN,
                    subjectType: self::AUDIT_SUBJECT,
                    subjectId: (string) $identityId,
                    context: ['second_factor' => $method],
                );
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
     * The sign-out entry itself, written under whichever actor the caller has
     * decided on.
     */
    private function auditSignOut(int $identityId): void
    {
        $this->audit->write(
            action: self::AUDIT_ACTION_SIGNED_OUT,
            subjectType: self::AUDIT_SUBJECT,
            subjectId: (string) $identityId,
        );
    }
}
