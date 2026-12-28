<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Contracts;

use SensitiveParameter;

/**
 * Checks one typed credential on the central host, and ends a session
 * (Phase 2 deliverable 3, decision 0004, task T9).
 *
 * The published way in to central sign-in, and the only part of it an
 * application may name. The implementation,
 * `OpenTibbStack\Core\Identity\VerifyCredentials`, is a core internal
 * (decision 0014 section 3), and so are the session keys, the account-type rule
 * and the audit actions — a sign-in screen is a view and a route, and everything
 * underneath it is a decision the framework makes in one place on the server
 * (AGENTS.md rules 16 and 17).
 *
 * ## Why the answer is a bool and carries no reason
 *
 * Because the screen must not be able to say one. Five different things refuse a
 * sign-in — an address no account holds, a wrong password, an account with no
 * password yet, an account type that may not sign in, and (task T15) a suspended
 * account — and every one of them answers the person identically, in the same
 * bytes and in the same time. A reason handed to the caller is a reason a
 * template will eventually render, and "no such account" is how a stranger
 * enumerates who banks here. The reason stays on the server, where the
 * implementation uses it and nothing else does.
 *
 * ## It costs exactly one hash comparison, whatever the answer
 *
 * Including for an address no account holds. The implementation compares
 * against a dummy hash in that case, so that a refusal cannot be told from
 * another refusal by how long it took.
 *
 * ## What a true answer means, and what it does not
 *
 * The password was correct, the account may sign in, and the session has been
 * put into "password verified, second factor pending". It does **not** mean
 * anybody is signed in: MFA is mandatory for practice users and platform admins
 * from the first sign-in (Phase 2 deliverable 5) and arrives in tasks T12 to
 * T14, so nothing calls Laravel's guard yet and `$request->user()` stays null.
 * Every access rule therefore still refuses, with no second enforcement surface
 * to keep in step.
 */
interface VerifiesCredentials
{
    /**
     * Verify one typed credential and, if it is good, begin the second factor.
     *
     * True: the password was correct, the account may sign in, and the pending
     * state has been stored. False: refused, for a reason the caller is never
     * told. Costs exactly one hash comparison either way.
     *
     * Both parameters carry `#[SensitiveParameter]`, which is part of the
     * contract rather than decoration: PHP writes a stack trace with the first
     * fifteen characters of every scalar argument unless
     * `zend.exception_ignore_args` is on, so an exception reported from anywhere
     * below this call would otherwise put the address and the start of the
     * password in the application log (`AGENTS.md` rule 11). An implementer who
     * drops the attribute reintroduces that, and
     * `tests/Architecture/SensitiveParameterTest.php` fails the check command.
     *
     * @param  string  $email  Exactly as typed. Folded, checked and never
     *                         echoed by the implementation; a caller that holds
     *                         something which is not a string passes an empty
     *                         one rather than guessing.
     * @param  string  $password  Exactly as typed. Never logged, never put in a
     *                            message, never audited.
     */
    public function verify(
        #[SensitiveParameter] string $email,
        #[SensitiveParameter] string $password,
    ): bool;

    /**
     * End whatever this session held, having audited it.
     *
     * Safe to call when it held nothing: a sign-out that nobody was signed in
     * for is not an error, and answering differently would say whether a session
     * existed.
     */
    public function signOut(): void;

    /**
     * End every session this account holds, on every host and every device, and
     * then this one (Phase 2 deliverable 13, decision 0026 sections 3 and 11,
     * task T17).
     *
     * This is what the one sign-out control on the central account page does.
     * There is no separate "sign out everywhere": somebody with one account,
     * pressing one button, meant every practice they had open and every device
     * they left signed in.
     *
     * It also refuses a half-finished sign-in and an unspent handoff token
     * belonging to that account, which is the same thing said once more: what is
     * revoked is the account's ability to open a session with what it was opened
     * with, not a list of sessions somebody has to enumerate.
     *
     * **A session that was only ever pending ends locally and revokes nothing.**
     * Somebody who knows only the password must not be able to sign the owner out
     * of everything, which would turn a stolen password into a denial of service.
     *
     * **The asking session always ends**, whatever happened to the rest. A
     * sign-out that left a verified session standing because a database was
     * unreachable is the one outcome a sign-out must not have.
     *
     * @return bool True when there was nothing to revoke, or when it was revoked.
     *              False when somebody was signed in and their other sessions
     *              could not be ended, and when it could not be read whether
     *              anybody was — "cannot tell" is never answered as "nobody", or
     *              somebody would be told that sessions had been ended which had
     *              not. The caller says so in one sentence and never why.
     */
    public function signOutEverywhere(): bool;
}
