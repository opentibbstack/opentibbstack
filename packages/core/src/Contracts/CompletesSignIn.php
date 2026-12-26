<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Contracts;

/**
 * Turns a pending session that has passed its second factor into a signed-in
 * one (Phase 2 deliverable 5, decisions 0004, 0021 and 0022, task T14).
 *
 * The published way in to the last step of central sign-in, and the only part of
 * it an application may name. The implementation,
 * `OpenTibbStack\Core\Identity\SignInSession`, is a core internal (decision 0014
 * section 3), and so are the session keys, the account-type rule and the audit
 * action — a "Continue" button is a view and a route, and everything underneath
 * it is a decision the framework makes in one place on the server (AGENTS.md
 * rules 16 and 17).
 *
 * `OpenTibbStack\Core\Identity\SignInSession` is also the only class in OTS that
 * may call Laravel's guard at all, which
 * `skeleton/tests/Architecture/GuardCallBoundaryTest.php` fails the check command
 * over (decision 0022 section 1). An application that calls `Auth::login()` for
 * itself has built a second authentication surface beside this one.
 *
 * ## It takes no identity
 *
 * Which account is being signed in is read on the server, from the "password
 * verified, second factor pending" state that
 * `OpenTibbStack\Core\Identity\PendingSecondFactor` holds, and only while that
 * state is inside its window. There is deliberately no parameter: a caller that
 * could name an account could name somebody else's (AGENTS.md rule 17).
 *
 * ## Why this is a step of its own, and not the end of a factor check
 *
 * A passed factor does not sign anybody in. Enrolling a further factor is
 * permitted only from a pending session that has already passed one (decision
 * 0021 section 6), and the screens that do it declare `ots.central:pending`, so
 * signing somebody in the instant a factor passed would make "add a passkey"
 * unreachable for the one session that is allowed to do it. The pass therefore
 * stands, the person is shown what they can still do, and this is what they ask
 * for when they are finished.
 *
 * ## What a true answer means
 *
 * The session had a verified password inside its window, a pass for that same
 * identity, an identity row that still exists, still has a password and still
 * holds a confirmed second factor, and an account type that may sign in. The
 * sign-in has been audited, the guard has been called, the pending state is
 * gone and the pending screens refuse from here on.
 *
 * ## Refusals carry no reason
 *
 * `complete()` answers a bool. A stale window, a missing pass, a pass earned by
 * another identity, a deleted row, a password that has been taken away, an
 * account that no longer holds a factor and an account type that may not sign in
 * all answer `false`. A reason handed to the caller is a reason a template will
 * eventually render.
 */
interface CompletesSignIn
{
    /**
     * Sign in the account this session has proved, if it still may be.
     *
     * True: the guard has been called and the audit entry is committed. False:
     * refused, for a reason the caller is never told. The caller ends the
     * attempt — {@see VerifiesCredentials::signOut()} — rather than leaving a
     * pass standing that a refusal has just rejected.
     *
     * A sign-in that could not be audited throws rather than answering, exactly
     * as an accepted password does: rule 18 says a login writes an entry, so the
     * honest outcome of an unwritable audit log is that nothing happened. The
     * exception is the same one `VerifiesCredentials::verify()` throws and the
     * skeleton already renders as a 503; it is a core internal and is not named
     * here for that reason.
     */
    public function complete(): bool;
}
