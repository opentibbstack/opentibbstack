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
 * Proving again, for a sensitive action, that the person at the keyboard is the
 * account that is signed in (Phase 2 deliverable 13, decision 0026 section 13,
 * task T17 PR B).
 *
 * The published way in. Everything that decides anything — which account a
 * ceremony belongs to, which credential version it is checked against, how much
 * an attempt costs, what is audited, how long a pass stays good for — is behind
 * this interface, in core, on the server. An application renders two controls and
 * coerces two request bodies.
 *
 * ## Four methods, and why not more
 *
 * Three obvious extras are deliberately absent:
 *
 *  - **"is this session recent?"** The middleware that asks it,
 *    `Identity\RequireRecentFactor`, is core's own and asks core's own class.
 *    Publishing the question would publish a thing a template could hide a button
 *    with, and hiding a button is not access control (AGENTS.md rule 16).
 *  - **"does this account hold a passkey?"** It is exactly
 *    `passkeyOptions() !== null`, and a page that renders the control needs the
 *    options anyway.
 *  - **"what is the canonical host?"** {@see ChoosesSecondFactor::canonicalHost()}
 *    already publishes it, and that method reads configuration alone.
 *
 * ## Which account, and never from input
 *
 * The signed-in one, resolved on the server. No method here takes an identity, a
 * credential or a tenant: a caller that could name an account could name somebody
 * else's (AGENTS.md rule 17).
 *
 * ## Nothing opens, ends or extends a session
 *
 * No implementation of this may call Laravel's guard — decision 0022 section 1
 * gives that to one class — and none may write an `ots.session_*` stamp. A
 * re-authentication proves something about a session that already exists; it is
 * not a second sign-in.
 *
 * ## One answer for every refusal
 *
 * Both verify methods answer `false` and carry no reason. A wrong code, a code
 * already spent, a stale challenge, a challenge issued to another account, an
 * unknown credential, a bad signature, a regressed counter and a session opened
 * before the account's credentials changed are one answer to the person, because
 * a different sentence per cause tells somebody holding a stolen session which of
 * those they are up against.
 *
 * Published (decision 0014 section 1). A change to this interface needs a
 * proposal.
 */
interface ReAuthenticates
{
    /**
     * Whether this account holds a confirmed authenticator factor.
     *
     * What decides whether the code form is rendered at all. A form that always
     * refuses is worse than no form, and this is a server answer about the
     * account rather than a capability: the verification below applies the same
     * rule whatever a page shows.
     */
    public function offersTotp(): bool;

    /**
     * The assertion options for this account, as JSON, or null.
     *
     * Null when a ceremony cannot run: the account holds no passkey, the
     * installation has passkeys switched off, or this is not the host whose name
     * is in every credential already registered (decision 0021 section 3). Each
     * call issues a fresh single-use challenge and replaces any previous one, so
     * a page load is what mints one and a stale tab cannot.
     */
    public function passkeyOptions(): ?string;

    /**
     * One authenticator code.
     *
     * An acceptance that could not be recorded raises an exception rather than
     * answering false: the code was right, the platform could not record that it
     * was, and the honest outcome is that nothing happened — nothing is written,
     * the code is not spent, and no pass is recorded. The application maps it to
     * a page; the type is core's and is deliberately not named here, because a
     * published contract naming an internal class would publish the class.
     *
     * @param  string  $code  Exactly as it arrived. A value that is not six ASCII
     *                        digits is refused at the cost of a wrong code.
     * @return bool True when a recent pass has been recorded.
     */
    public function verifyCode(#[SensitiveParameter] string $code): bool;

    /**
     * One assertion response.
     *
     * An acceptance that could not be recorded raises, on {@see verifyCode()}'s
     * terms and for its reason.
     *
     * @param  string  $response  The browser's JSON, exactly as it arrived. An
     *                            oversized or unreadable body is refused like any
     *                            other failure.
     * @return bool True when a recent pass has been recorded.
     */
    public function verifyPasskey(#[SensitiveParameter] string $response): bool;
}
