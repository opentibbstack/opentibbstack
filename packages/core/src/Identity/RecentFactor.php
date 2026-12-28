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
 * Whether this signed-in session has proved itself recently (Phase 2 deliverable
 * 13, decision 0026 section 13, task T17 PR B).
 *
 * The one class in OTS that may spell an `ots.recent_*` session key, which is the
 * fourth such vocabulary: {@see PendingSecondFactor} holds `ots.pending_*`,
 * `ots.second_factor*`, `ots.factor_*` and `ots.passkey_challenge*`,
 * {@see HandoffSession} holds `ots.handoff_*` and {@see SessionLifetime} holds
 * `ots.session_*`. The literals are pinned to this file by the sweep in
 * `skeleton/tests/Architecture/GuardCallBoundaryTest.php`, because a second
 * writer spelling the same key is a second place a credential prompt can be
 * satisfied.
 *
 * ## Why these are not `ots.factor_*`
 *
 * `ots.factor_at` and `ots.factor_method` survive a completed sign-in and answer
 * *which factor opened this session*, which is what the Phase 4 security
 * dashboard reads. Three things make them the wrong place to read a recency
 * decision from, and all three matter:
 *
 *  - rewriting them on a re-authentication would make the dashboard answer that
 *    question with the wrong fact — a session opened with a code and later
 *    confirmed with a passkey would read back `passkey`;
 *  - they legitimately hold `recovery` ({@see RecoveryCodes::SECOND_FACTOR}), and
 *    a recovery code is never a recent proof (see {@see STRONG_METHODS});
 *  - they carry no identity beside them. Today every writer of that pair runs
 *    immediately before `Auth::login()` for the account being signed in, so the
 *    pair does belong to the signed-in identity — but that is an invariant held
 *    up by an architecture test, and task T16 is about to make one session act as
 *    two accounts. A capability is bound to an account by data here, not by an
 *    invariant elsewhere.
 *
 * So the sign-in writes **both**: `PendingSecondFactor::completed()` keeps
 * recording how the session was opened, and {@see SignInSession::complete()}
 * calls {@see record()} with the time the factor was **verified**, which is where
 * the gate reads from and the only place it reads from.
 *
 * ## The time is the factor's, never the sign-in's
 *
 * `complete()` runs when somebody presses Continue, which may be up to
 * `PendingSecondFactor::WINDOW_SECONDS` — ten minutes — after the code or the
 * assertion was actually checked. Recording the moment of the press would hand a
 * fresh five minutes to a proof that is already ten minutes old, which is the one
 * thing a recency window must not do. So the caller reads the pass time out of
 * the pending state and passes it in.
 *
 * ## Fail closed, one answer for every cause
 *
 * {@see isRecentFor()} is false for no pass at all, a pass recorded for another
 * account, a method outside {@see STRONG_METHODS}, a value that is not an
 * integer, a pass older than {@see WINDOW_SECONDS} — and a pass whose time lies
 * in the **future**, which is a clock that moved backwards or a session somebody
 * has edited, and is not a reason to trust anything. The same rule applies to a
 * challenge.
 *
 * Internal (decision 0014 section 3). The keys are deliberately not published:
 * an application that could read them would be an application that could write
 * them.
 */
final readonly class RecentFactor
{
    /**
     * When the pass was given, as a Unix timestamp.
     */
    public const string AT_KEY = 'ots.recent_at';

    /**
     * Which kind of factor gave it. One of {@see STRONG_METHODS}.
     */
    public const string METHOD_KEY = 'ots.recent_method';

    /**
     * Which account it belongs to.
     */
    public const string IDENTITY_KEY = 'ots.recent_identity';

    /**
     * The passkey challenge a re-authentication ceremony is waiting on.
     *
     * A different key from `ots.passkey_challenge`, and that separation is the
     * whole mechanism rather than a tidiness: a challenge issued for a sign-in
     * cannot satisfy a re-authentication and the reverse, because the two are not
     * in the same place. `PendingSecondFactor` clears its challenge on a completed
     * sign-in, and the sign-in screens that read it are `ots.central:pending`,
     * which a signed-in session does not satisfy.
     */
    public const string CHALLENGE_KEY = 'ots.recent_challenge';

    public const string CHALLENGE_AT_KEY = 'ots.recent_challenge_at';

    public const string CHALLENGE_IDENTITY_KEY = 'ots.recent_challenge_identity';

    /**
     * How long a pass stays recent, in seconds.
     *
     * Five minutes, and a constant rather than an operator setting. Decision 0026
     * section 7 made the two session deadlines settings with limits and a boot
     * refusal because an operator genuinely needs to shorten them; nothing asks
     * for this one, and a configurable window would need its own range, its own
     * boot refusal and its own rule about how it relates to the idle deadline.
     *
     * Inclusive at the limit, as `PendingSecondFactor::isPending()` is: a pass
     * exactly 300 seconds old is still recent and one second later is not, stated
     * so that the boundary is a decision rather than whichever comparison was
     * typed.
     */
    public const int WINDOW_SECONDS = 300;

    /**
     * How long a re-authentication challenge stays good for, in seconds.
     *
     * The same five minutes `PendingSecondFactor::PASSKEY_CHALLENGE_SECONDS`
     * gives a sign-in challenge, for that constant's reason: long enough to find
     * a hardware key and touch it, short enough that a challenge captured from a
     * page is worthless by the time it is replayed.
     */
    public const int CHALLENGE_SECONDS = 300;

    /**
     * The factor kinds that count as a recent proof.
     *
     * `totp` and `passkey`, and deliberately **not** `recovery`. This is the pair
     * {@see RecoveryCodes::REPLACEMENT_METHODS} already names, for decision 0023
     * section 5's reason: a recovery code is a way back into an account whose
     * factor is not to hand, it is single use, and somebody who has just spent one
     * has told the platform their factor is unavailable. It is not a fresh proof
     * of presence.
     *
     * @var list<string>
     */
    public const array STRONG_METHODS = [VerifyTotp::SECOND_FACTOR, VerifyPasskey::SECOND_FACTOR];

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
     * Record that this account has proved itself, at the time it proved itself.
     *
     * Called by {@see SignInSession::complete()} with the pass time read out of
     * the pending state, and by {@see ReAuthentication} with the time the code or
     * the assertion was accepted. A method outside {@see STRONG_METHODS} writes
     * **nothing**: a recovery-code sign-in leaves the keys exactly as they were,
     * which for a fresh session is absent.
     *
     * No session regeneration. The id was rotated when the password was accepted
     * and again by the guard, and a re-authentication opens nothing.
     *
     * @param  int  $at  When the factor was checked, as a Unix timestamp. Never
     *                   the moment this method is called: see the class docblock.
     */
    public function record(int $identityId, string $method, int $at): void
    {
        if (! in_array($method, self::STRONG_METHODS, true)) {
            return;
        }

        $session = ($this->session)();

        $session->put(self::AT_KEY, $at);
        $session->put(self::METHOD_KEY, $method);
        $session->put(self::IDENTITY_KEY, $identityId);
    }

    /**
     * Whether this session holds a recent pass belonging to this account.
     *
     * Four things have to hold, and each closes a different hole: the pass exists,
     * it **names** this account, the method is a strong one, and it is inside the
     * window and not in the future.
     *
     * @param  int  $identityId  The signed-in account, resolved on the server by
     *                           the caller, never from input (AGENTS.md rule 17).
     */
    public function isRecentFor(int $identityId): bool
    {
        $session = ($this->session)();

        if ($session->get(self::IDENTITY_KEY) !== $identityId) {
            return false;
        }

        $method = $session->get(self::METHOD_KEY);

        if (! is_string($method) || ! in_array($method, self::STRONG_METHODS, true)) {
            return false;
        }

        return self::within(self::integer($session->get(self::AT_KEY)), self::WINDOW_SECONDS, ($this->now)());
    }

    /**
     * Issue a challenge for this account, replacing any previous one.
     *
     * One challenge per session, replaced on every page load — the rule
     * `PendingSecondFactor::issuePasskeyChallenge()` sets and for its reason: a
     * per-tab store would mean a tab identifier from the client deciding which
     * challenge is valid, which is the kind of claim AGENTS.md rule 17 refuses. A
     * second tab therefore invalidates the first.
     *
     * @param  string  $challenge  Raw bytes from the caller's CSPRNG.
     */
    public function issueChallenge(string $challenge, int $identityId): void
    {
        $session = ($this->session)();

        $session->put(self::CHALLENGE_KEY, base64_encode($challenge));
        $session->put(self::CHALLENGE_AT_KEY, ($this->now)());
        $session->put(self::CHALLENGE_IDENTITY_KEY, $identityId);
    }

    /**
     * Take this account's challenge and forget it, whatever happens next.
     *
     * **Consumed before verification**, which is the point: a challenge left
     * standing after a failed ceremony is a challenge somebody can grind
     * signatures against (decision 0021 section 5). Null when there is none, when
     * it was issued to another account, when its time is not an integer, when it
     * is older than {@see CHALLENGE_SECONDS} and when its time is in the future —
     * and the three keys are forgotten in every one of those cases too.
     */
    public function takeChallenge(int $identityId): ?string
    {
        $session = ($this->session)();

        $stored = $session->get(self::CHALLENGE_KEY);
        $issuedAt = self::integer($session->get(self::CHALLENGE_AT_KEY));
        $owner = $session->get(self::CHALLENGE_IDENTITY_KEY);

        $session->forget(self::CHALLENGE_KEY);
        $session->forget(self::CHALLENGE_AT_KEY);
        $session->forget(self::CHALLENGE_IDENTITY_KEY);

        if (! is_string($stored) || $stored === '' || $owner !== $identityId) {
            return null;
        }

        if (! self::within($issuedAt, self::CHALLENGE_SECONDS, ($this->now)())) {
            return null;
        }

        $decoded = base64_decode($stored, true);

        return is_string($decoded) && $decoded !== '' ? $decoded : null;
    }

    /**
     * Whether a recorded time is inside a window ending now.
     *
     * False for null, false past the window, and false for a time in the
     * **future**: a clock that moved backwards, or a session somebody has edited,
     * is not a reason to trust a proof. Inclusive at both ends — a pass given this
     * second counts, and so does one exactly `$seconds` old.
     */
    private static function within(?int $at, int $seconds, int $now): bool
    {
        if ($at === null || $at > $now) {
            return false;
        }

        return $now - $at <= $seconds;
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
