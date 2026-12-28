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
 * Creates and checks the recovery codes of the session that is signing in
 * (Phase 2 deliverable 5, decision 0023, task T14).
 *
 * The published way in to recovery codes, and the only part of them an
 * application may name. The implementation,
 * `OpenTibbStack\Core\Identity\RecoveryCodes`, is a core internal (decision 0014
 * section 3), and so are the table, the code format, the hashing and the audit
 * actions — a recovery screen is a view and a route, and everything underneath it
 * is a decision the framework makes in one place on the server (AGENTS.md rules
 * 16 and 17).
 *
 * ## Every method acts on the session, and takes no identity
 *
 * Which account is being recovered is read on the server, from the "password
 * verified, second factor pending" state that
 * `OpenTibbStack\Core\Identity\PendingSecondFactor` holds, and only while that
 * state is inside its window. There is deliberately no identity parameter
 * anywhere: a caller that could name an account could name somebody else's.
 *
 * With no pending session every method answers as though there were nothing to
 * recover — `false` and `null` — because no route reaches that far: the screens
 * declare `ots.central:pending` and the middleware refuses first.
 *
 * ## What a true answer from `verify()` means, and what it does not
 *
 * The code was well formed, it belonged to this session's account, it had not
 * been spent, the account still holds a confirmed factor of either kind, the
 * session is not stale, and the session has been marked as having passed its
 * second factor with the method `recovery`. It does **not** mean anybody is
 * signed in: `OpenTibbStack\Core\Contracts\CompletesSignIn` is still what calls
 * the guard, and it refuses while the account holds no unused code.
 *
 * ## Refusals carry no reason, and cost the same
 *
 * `verify()` answers a bool. No codes at all, an unknown selector, a wrong
 * verifier, a code already spent, a value that is not a code, an account with no
 * confirmed factor and a session opened before the credentials changed all answer
 * `false`, in the same bytes and for exactly one hash comparison and one
 * `SELECT`. A reason handed to the caller is a reason a template will eventually
 * render.
 */
interface VerifiesRecoveryCodes
{
    /**
     * Whether this session's account holds at least one unused code.
     *
     * What a page asks to decide whether to offer the recovery route at all. The
     * narrower question — may this session *use* one — is answered by
     * `verify()`, which additionally requires a confirmed second factor.
     */
    public function isEnrolled(): bool;

    /**
     * Check one code against this session's account.
     *
     * True: it was correct, it had not been spent, and the session has been
     * marked as having passed its second factor. False: refused, for a reason the
     * caller is never told.
     *
     * @param  string  $code  Exactly as typed. ASCII spaces and hyphens are
     *                        stripped and lower case is folded up; anything that
     *                        is not then 24 characters of the code alphabet is
     *                        refused at the same cost as a wrong code. Never
     *                        logged, never put in a message, never audited.
     */
    public function verify(#[SensitiveParameter] string $code): bool;

    /**
     * Create a fresh set of codes, replacing any this account holds, or null when
     * this session may not.
     *
     * Null means: no pending session; a session that has not passed a second
     * factor; a session opened before the account's credentials changed; or an
     * account that still holds unused codes and whose pass was itself a recovery
     * code ({@see mayReplace()}).
     *
     * The returned strings are **credentials**. Render them once and nothing
     * else: never log them, never put them in an exception message, a cache key
     * or a queue payload (AGENTS.md rule 11), and send `Cache-Control: no-store`
     * on the response that carries them (decision 0023 section 3). There is no
     * route that can show them again, by design.
     *
     * @return list<string>|null The codes, formatted for reading. A plain list
     *                           rather than a published value class: strings that
     *                           are only ever rendered need no behaviour, and a
     *                           new published class is a new frozen surface
     *                           (decision 0014).
     */
    public function createCodes(): ?array;

    /**
     * Whether this session may replace a set that still has unused codes.
     *
     * True when the pass this session earned was an authenticator code or a
     * passkey. A recovery code may not mint ten more while the set it came from
     * still has some left, because that turns a single-use credential into a
     * renewable one. With no unused code remaining, any pass will do and
     * {@see createCodes()} permits it — this method is what a page asks to decide
     * whether to show a "replace" control.
     */
    public function mayReplace(): bool;
}
