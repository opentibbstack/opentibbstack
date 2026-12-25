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
 * Task T12 added the second mark, {@see SECOND_FACTOR_KEY}, and the window the
 * first one is good for. It still signs nobody in.
 *
 * ## Nobody is signed in, and that is the enforcement
 *
 * This class does **not** call Laravel's guard. There is no `Auth::login()`
 * anywhere in tasks T9 or T12, so `$request->user()` stays null for a person
 * whose password has just been accepted and whose code has just been checked,
 * and every refusal task T7 built still holds unchanged: `ots.central`
 * redirects them back to the sign-in screen and `ots.can` answers the neutral
 * page. The only routes that read the state below are the second-factor screens,
 * which declare `ots.central:pending` and are served to a pending session and to
 * nobody else.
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
 * ## The window, and why it is enforced here
 *
 * Task T9 recorded the timestamp and enforced nothing, and said that whichever
 * task first read the state would decide what a stale one means. Task T12 is
 * that task, and it enforces {@see WINDOW_SECONDS}: past it, {@see isPending()}
 * is false and {@see activeIdentityId()} is null, so the second-factor screens
 * answer exactly as they do for somebody who never typed a password — the
 * redirect to the sign-in screen that already existed.
 *
 * It is enforced **here** and not in the middleware or a controller for one
 * reason: there is one place for it, and task T13's passkey screens inherit it
 * without writing anything. The number is a constant rather than configuration
 * because session security is deliverable 13 (task T17), which owns the idle and
 * absolute timeouts and replaces this with a configured one.
 *
 * Why there is a window at all: the code screen is unthrottled until task T18,
 * and an unbounded pending state would hand somebody who learns a password once
 * an unlimited number of guesses at the second factor forever. Ten minutes is
 * the bound that costs nothing and is honest about what it is.
 *
 * {@see identityId()} deliberately does **not** apply the window: sign-out reads
 * it, and a stale session is still a session worth auditing the end of.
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
     * The session key holding when the second factor was passed, as a Unix
     * timestamp (task T12).
     *
     * Named for what it is and not for what it will become: this is not
     * `auth.id` either, and task T14 is the only thing that may read it as a
     * reason to call the guard.
     */
    public const string SECOND_FACTOR_KEY = 'ots.second_factor_at';

    /**
     * How long a pending second factor stays good for, in seconds (task T12).
     *
     * Ten minutes, measured from when the password was accepted and not from the
     * last request: this bounds how long the unthrottled code screen is
     * reachable, and an activity-based window would let an attacker hold it open
     * by guessing.
     */
    public const int WINDOW_SECONDS = 600;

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
     * When the password was accepted, as a Unix timestamp, or null.
     *
     * Raw, like {@see identityId()}: the window is applied by
     * {@see isPending()}.
     */
    public function pendingSince(): ?int
    {
        $value = ($this->session)()->get(self::SINCE_KEY);

        return is_int($value) ? $value : null;
    }

    /**
     * Whether this session holds a verified password, inside the window, and
     * nothing further.
     *
     * A missing or non-integer timestamp is treated as expired rather than as
     * "no window": a session that cannot say when its password was accepted is
     * not one to keep serving the code screen to.
     */
    public function isPending(): bool
    {
        if ($this->identityId() === null) {
            return false;
        }

        $since = $this->pendingSince();

        if ($since === null) {
            return false;
        }

        // Inclusive at the limit: a session exactly WINDOW_SECONDS old is still
        // pending, and one second later is not. Stated so that the boundary is
        // a decision rather than whichever comparison was typed.
        return ($this->now)() - $since <= self::WINDOW_SECONDS;
    }

    /**
     * The identity whose password this session accepted, if that is still
     * current.
     *
     * What the second-factor path reads. Null for no pending state and for a
     * stale one, which are the same thing to every caller: the middleware sends
     * both to the sign-in screen.
     */
    public function activeIdentityId(): ?int
    {
        return $this->isPending() ? $this->identityId() : null;
    }

    /**
     * Record that this session has passed its second factor (task T12).
     *
     * The session is **not** regenerated again. Task T9 already rotated the id
     * when the password was accepted, a second rotation buys nothing, and the
     * pending state this is written beside has to survive.
     *
     * This signs nobody in. Task T14 reads this mark and
     * {@see IDENTITY_KEY} together, and is the only thing that may call the
     * guard.
     */
    public function markSecondFactorVerified(): void
    {
        ($this->session)()->put(self::SECOND_FACTOR_KEY, ($this->now)());
    }

    /**
     * When this session passed its second factor, as a Unix timestamp, or null.
     */
    public function secondFactorVerifiedAt(): ?int
    {
        $value = ($this->session)()->get(self::SECOND_FACTOR_KEY);

        return is_int($value) ? $value : null;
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
