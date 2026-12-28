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

/**
 * The three stamps a signed-in session carries (Phase 2 deliverable 13,
 * decision 0026 section 1, task T17).
 *
 * The one class in OTS that may spell an `ots.session_*` session key, in the
 * shape {@see PendingSecondFactor} holds `ots.pending_*` and `ots.factor_*` and
 * {@see HandoffSession} holds `ots.handoff_*`. The literals are pinned to this
 * file by the sweep in `skeleton/tests/Architecture/GuardCallBoundaryTest.php`,
 * because a second writer spelling the same key is a second place a deadline can
 * be moved.
 *
 * ## What each stamp answers
 *
 *  - {@see STARTED_AT_KEY} — when the **central** sign-in happened. Written once
 *    and never rewritten: entering a practice carries it across on the handoff
 *    token row rather than starting a second clock, so a person who enters a
 *    practice every eleven hours does not stay signed in for ever.
 *  - {@see SEEN_AT_KEY} — the last request that counted as activity. Moved by
 *    {@see touch()} and by nothing else.
 *  - {@see VERSION_KEY} — `identities.credential_version` as it stood when the
 *    sign-in was audited, read under the lock inside that transaction
 *    ({@see CredentialVersion::pendingVersionLocked()}). Comparing it against the
 *    row the guard loads anyway is how `ots:set-identity-password`,
 *    `ots:reset-identity-factors` and a person's own sign-out reach a session
 *    that is already signed in, on every host, with no session index and no
 *    extra query.
 *
 * ## Why these are not `PendingSecondFactor`'s keys
 *
 * `ots.factor_at` and `ots.factor_method` survive a completed sign-in and say
 * *which factor opened this session*. These three say *whether this session may
 * still act*. Two questions, two vocabularies, and decision 0022 section 1's
 * sweep already pins the first pair to that class.
 *
 * A re-authentication (task T17 PR B) moves **neither**. It writes a fourth
 * vocabulary of its own, `ots.recent_*`, owned by {@see RecentFactor}: rewriting
 * `ots.factor_at` would make the Phase 4 dashboard answer "which factor opened
 * this session" with the wrong fact, that pair legitimately holds `recovery`,
 * and it carries no identity beside it. And nothing may ever move
 * {@see STARTED_AT_KEY}.
 *
 * ## A missing stamp is not a usable session
 *
 * Every reader answers null rather than a guess, and the gate reads a null as a
 * refusal — `CredentialVersion`'s rule, applied to a signed-in session: fail
 * closed, one answer for every cause. That is also what happens to every session
 * that was signed in before this release.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class SessionLifetime
{
    /**
     * When the central sign-in happened, as a Unix timestamp.
     */
    public const string STARTED_AT_KEY = 'ots.session_started_at';

    /**
     * The last request that counted as activity, as a Unix timestamp.
     */
    public const string SEEN_AT_KEY = 'ots.session_seen_at';

    /**
     * The credential version this session was opened against.
     */
    public const string VERSION_KEY = 'ots.session_version';

    /**
     * @param  Closure(): Session  $session  The current session, as a factory:
     *                                       this is a singleton and the session
     *                                       is per request.
     * @param  Closure(): int  $now  The current Unix timestamp, injected so a
     *                               test can pin it without travelling.
     */
    public function __construct(
        private Closure $session,
        private Closure $now,
    ) {}

    /**
     * Stamp a session that has just been signed in on a central host.
     *
     * Called by {@see SignInSession::complete()} after `Auth::login()`, which
     * rotates the session id and keeps the data, so these three survive into the
     * session the person leaves with.
     *
     * @param  int  $version  The credential version read **under the lock**
     *                        inside the transaction that audited the sign-in.
     *                        Never a later read: a reset committing between that
     *                        read and here must leave this session holding the
     *                        old number, so that the next request ends it.
     */
    public function stamp(int $version): void
    {
        $session = ($this->session)();
        $at = ($this->now)();

        $session->put(self::STARTED_AT_KEY, $at);
        $session->put(self::SEEN_AT_KEY, $at);
        $session->put(self::VERSION_KEY, $version);
    }

    /**
     * Carry a central sign-in's origin onto a practice host's session (decision
     * 0024 section 10's shape, applied to the deadline).
     *
     * Called by {@see SignInSession::completeFromHandoff()} before the guard, and
     * by nothing else. The absolute deadline is **not** restarted here: the value
     * is the one the central session held when the token was issued, read off the
     * token row the server wrote.
     *
     * @param  int  $startedAt  The central sign-in's timestamp, from
     *                          `identity_handoff_token.session_started_at`.
     * @param  int  $version  The credential version the token row recorded, which
     *                        `HandoffAdmission` has just compared under the lock.
     */
    public function adopt(int $startedAt, int $version): void
    {
        $session = ($this->session)();

        $session->put(self::STARTED_AT_KEY, $startedAt);
        $session->put(self::SEEN_AT_KEY, ($this->now)());
        $session->put(self::VERSION_KEY, $version);
    }

    /**
     * Record that this request counted as activity.
     *
     * Called by {@see EnforceSessionLifetime} on a request that is not refused.
     * It moves one key: the absolute deadline is not a sliding window and no
     * request may extend it.
     */
    public function touch(): void
    {
        ($this->session)()->put(self::SEEN_AT_KEY, ($this->now)());
    }

    /**
     * When the central sign-in happened, or null when this session cannot say.
     */
    public function startedAt(): ?int
    {
        return self::integer(($this->session)()->get(self::STARTED_AT_KEY));
    }

    /**
     * The last request that counted as activity, or null.
     */
    public function seenAt(): ?int
    {
        return self::integer(($this->session)()->get(self::SEEN_AT_KEY));
    }

    /**
     * The credential version this session was opened against, or null.
     */
    public function version(): ?int
    {
        return self::integer(($this->session)()->get(self::VERSION_KEY));
    }

    /**
     * A stored value, as an integer, or null for anything else.
     *
     * A session is client-held state and what it holds is a claim rather than a
     * fact (AGENTS.md rule 17); a value that is not an integer is read as "this
     * session cannot say", which every caller answers as a refusal.
     */
    private static function integer(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }
}
