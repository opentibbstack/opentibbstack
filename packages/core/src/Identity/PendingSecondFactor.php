<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Closure;
use Illuminate\Contracts\Session\Session;
use OpenTibbStack\Core\Models\Landlord\Identity;

/**
 * "Password verified, second factor pending": the only state central sign-in
 * can reach in Phase 2 (deliverable 3, task T9).
 *
 * MFA is mandatory for practice users and platform admins from the first
 * sign-in — no grace period and no toggle (deliverable 5) — and those are the
 * only two account types that may sign in at all. Time-based codes are task T12,
 * passkeys T13 and enforcement T14, so T9 ships the half of sign-in that exists
 * and stops exactly where the second factor would start.
 *
 * ## Nobody is signed in, and that is the enforcement
 *
 * This class does **not** call Laravel's guard. There is no `Auth::login()`
 * anywhere in task T9, so `$request->user()` stays null for a person whose
 * password has just been accepted, and every refusal task T7 built still holds
 * unchanged: `ots.central` redirects them back to the sign-in screen and
 * `ots.can` answers the neutral page. No route reads the state below, because
 * no route accepts it.
 *
 * The alternative — signing somebody in and then adding a check that refuses
 * every screen until MFA is verified — was rejected: the window between the two
 * is the whole attack, it is a second enforcement surface over the one task T7
 * just built, and `actingAs` in a test would not set the flag, so every later
 * test would exercise a path production never takes.
 *
 * ## What is stored
 *
 * The identity's id and the time the password was accepted. Nothing else: not
 * the address, not the account type, not a tenant — a membership is read where
 * it is needed and never cached in a cookie-backed store (AGENTS.md rule 17).
 * The session itself is regenerated first, so the id is never written into a
 * session identifier somebody else chose (fixation).
 *
 * The timestamp is recorded and **not enforced**. An expiry is a timeout, and
 * timeouts are deliverable 13 (task T17); task T14 is the first code that reads
 * this state at all, and it decides what a stale one means.
 *
 * Internal (decision 0014 section 3). The keys are deliberately not published:
 * an application that could read them would be an application that could write
 * them.
 */
final class PendingSecondFactor
{
    /**
     * The session key holding the identity whose password was accepted.
     *
     * Prefixed, so it cannot collide with an application's own session data, and
     * named for what it is rather than for what it will become: this is not
     * `auth.id`, and nothing should read it as one.
     */
    public const string IDENTITY_KEY = 'ots.pending_identity';

    /**
     * The session key holding when the password was accepted, as a Unix
     * timestamp.
     */
    public const string SINCE_KEY = 'ots.pending_at';

    /**
     * @param  Closure(): Session  $session  The current session, as a factory:
     *                                       this is a singleton and the session
     *                                       is per request.
     * @param  Closure(): int  $now  The current Unix timestamp, injected so a
     *                               test can pin it without travelling.
     */
    public function __construct(
        private readonly Closure $session,
        private readonly Closure $now,
    ) {}

    /**
     * Record that this identity's password was accepted, on a fresh session id.
     */
    public function begin(Identity $identity): void
    {
        $session = ($this->session)();

        // Before anything is written: a session id that was chosen by somebody
        // else must not become the session that holds a verified password.
        $session->regenerate();

        $session->put(self::IDENTITY_KEY, $identity->id);
        $session->put(self::SINCE_KEY, ($this->now)());
    }

    /**
     * The identity whose password this session has accepted, or null.
     *
     * Read as an id and nothing more. A caller that needs the row reads it from
     * the landlord database; a session is client-held state, and what it says
     * about an account is a claim rather than a fact (AGENTS.md rule 17).
     */
    public function identityId(): ?int
    {
        $value = ($this->session)()->get(self::IDENTITY_KEY);

        return is_int($value) ? $value : null;
    }

    /**
     * Whether this session holds a verified password and nothing further.
     */
    public function isPending(): bool
    {
        return $this->identityId() !== null;
    }

    /**
     * Throw the session away entirely.
     *
     * `invalidate()` rather than forgetting the two keys: on sign-out there is
     * nothing in the session worth keeping, and flushing everything means a key
     * added by a later task cannot be forgotten about here.
     * `regenerateToken()` afterwards, so the next page's form carries a CSRF
     * token that belongs to the new session.
     */
    public function end(): void
    {
        $session = ($this->session)();

        $session->invalidate();
        $session->regenerateToken();
    }
}
