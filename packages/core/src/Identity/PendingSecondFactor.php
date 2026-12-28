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
 * This class does **not** call Laravel's guard. `$request->user()` stays null
 * for a person whose password has just been accepted and whose code has just
 * been checked, and every refusal task T7 built still holds unchanged:
 * `ots.central` redirects them back to the sign-in screen and `ots.can` answers
 * the neutral page. The only routes that read the state below are the
 * second-factor screens, which declare `ots.central:pending` and are served to a
 * pending session and to nobody else.
 *
 * Task T14 ships the one class that may call the guard,
 * {@see SignInSession}, and it calls it only when somebody asks to finish —
 * which is why a passed factor still leaves this state standing, and why
 * {@see completed()} rather than `markSecondFactorVerified()` is what ends it.
 * Decision 0022 section 1 and
 * `skeleton/tests/Architecture/GuardCallBoundaryTest.php` keep that to one
 * class.
 *
 * The alternative — signing somebody in and then adding a check that refuses
 * every screen until MFA is verified — was rejected: the window between the two
 * is the whole attack, it is a second enforcement surface over the one task T7
 * just built, and `actingAs` in a test would not set the flag, so every later
 * test would exercise a path production never takes.
 *
 * ## What is stored
 *
 * The identity's id, the time the password was accepted and, from task T14, the
 * credential version the row held at that moment. Nothing else: not the address,
 * not the account type, not a tenant — a membership is read where it is needed
 * and never cached in a cookie-backed store (AGENTS.md rule 17). The version is a
 * counter and says nothing about the person or about any credential's content.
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
 * Why there is a window at all: an unbounded pending state would hand somebody
 * who learns a password once an unlimited number of guesses at the second factor
 * forever. Ten minutes is the bound that costs nothing and is honest about what
 * it is. Task T18 added the other half — one wait ladder per account, shared by
 * every surface that checks a factor and cleared by none of the things a password
 * holder can do — and the two are not the same bound: this one limits how long a
 * session stays usable, and that one limits how many attempts it may make.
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
     * The session key holding the identity's credential version as it stood when
     * the password was accepted (task T14, decision 0023 section 7).
     *
     * What makes an operator's password change or factor reset retroactive across
     * the ten-minute window. {@see CredentialVersion} compares this against the
     * stored row, and every step that shows or stores a factor secret, creates or
     * spends a recovery code, or completes a sign-in refuses when the two no
     * longer agree.
     *
     * Written from the row {@see begin()} is handed and **never** from a fresh
     * read: see that method.
     */
    public const string CREDENTIAL_VERSION_KEY = 'ots.pending_credential_version';

    /**
     * The session key naming the wait ladder this sign-in was charged against
     * (task T18, decision 0027).
     *
     * A completed sign-in clears the ladder it went through and no other. Which
     * one that was cannot be worked out later: a browser that has signed in here
     * before is charged against a ladder of its own, the shared one is keyed by a
     * derivation of the address, and the address is gone by the time Continue is
     * pressed. So the server remembers it here, beside the other three facts this
     * session was opened with.
     *
     * It holds `Identity\AttemptCounter`'s key suffix: a scope and either a keyed
     * pseudonym or a row id. **It is not personal data** and decision 0026 section
     * 10's inventory is extended by one machine-only value rather than bent — the
     * pseudonym is a one-way derivation under a key held on the application server,
     * so a session store nobody should be able to read anyway reveals no address
     * if they do, and the row id is a record id.
     */
    public const string LADDER_KEY = 'ots.pending_ladder';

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
     * The session key holding which factor was passed (task T13).
     *
     * `totp` or `passkey` today; task T14 adds a third for a recovery code. Task
     * T14 is the only thing that may read it, and it needs it: the audit entry
     * for a sign-in, re-authentication for sensitive actions (deliverable 13) and
     * the security dashboard (Phase 4 deliverable 10) all have to know which
     * factor answered.
     */
    public const string SECOND_FACTOR_METHOD_KEY = 'ots.second_factor_method';

    /**
     * The session key holding which identity the pass was earned for (task T13,
     * decision 0021 section 6).
     *
     * A pass belongs to the sign-in that earned it. Without this key a browser
     * that passed a factor as one identity and then typed a password for another
     * would carry the first pass into the second — and under decision 0021
     * section 6 that pass is what permits enrolling a further factor.
     */
    public const string SECOND_FACTOR_IDENTITY_KEY = 'ots.second_factor_identity';

    /**
     * The session keys a passkey ceremony holds between the page and the
     * response (task T13).
     *
     * The challenge itself, what it was issued for (`create` or `get`) and when.
     * A challenge is single use, is consumed before verification, and one issued
     * for one purpose is refused for the other.
     */
    public const string PASSKEY_CHALLENGE_KEY = 'ots.passkey_challenge';

    public const string PASSKEY_CHALLENGE_PURPOSE_KEY = 'ots.passkey_challenge_purpose';

    public const string PASSKEY_CHALLENGE_AT_KEY = 'ots.passkey_challenge_at';

    /**
     * When the factor that opened this **signed-in** session was passed, as a
     * Unix timestamp (task T14).
     *
     * A different key from {@see SECOND_FACTOR_KEY} and not a renaming of it.
     * That one means "this pending session has passed a factor" and is read
     * through the identity binding decision 0021 section 6 put on it, which
     * requires a pending session; once {@see completed()} has run there is no
     * pending session to bind to, and a reader that bypassed the binding to get
     * at the value would be a second way to read a pass. Two keys, two meanings.
     *
     * Kept across the sign-in because task T17 needs it for re-authentication
     * and the Phase 4 security dashboard needs it for "which factor answered".
     */
    public const string FACTOR_AT_KEY = 'ots.factor_at';

    /**
     * Which factor opened this signed-in session (task T14).
     */
    public const string FACTOR_METHOD_KEY = 'ots.factor_method';

    /**
     * Everything a new pending session throws away (decision 0021 section 6).
     *
     * Not the identity and not the password time: `begin()` writes those. These
     * are the keys that belong to a *previous* sign-in and must not survive into
     * the next one.
     *
     * The two signed-in keys are in the list for the same reason as the pass
     * itself: a browser that completed one sign-in and then typed another
     * account's password must not carry the first sign-in's factor facts into
     * the second.
     *
     * @var list<string>
     */
    private const array CLEARED_ON_BEGIN = [
        self::SECOND_FACTOR_KEY,
        self::SECOND_FACTOR_METHOD_KEY,
        self::SECOND_FACTOR_IDENTITY_KEY,
        self::PASSKEY_CHALLENGE_KEY,
        self::PASSKEY_CHALLENGE_PURPOSE_KEY,
        self::PASSKEY_CHALLENGE_AT_KEY,
        self::FACTOR_AT_KEY,
        self::FACTOR_METHOD_KEY,
    ];

    /**
     * Everything a completed sign-in throws away (task T14).
     *
     * The whole pending state: the identity, the password time, the pass and
     * any challenge. What is kept is copied out first, under the two keys above.
     *
     * Clearing the identity and the password time is what makes the pending
     * screens refuse from here on — `ots.central:pending` reads
     * {@see isPending()}, which is false without them — so a signed-in person
     * cannot reach the code screen, the passkey screens or the Continue POST
     * again, and gets the same redirect a stranger gets.
     *
     * @var list<string>
     */
    private const array CLEARED_ON_COMPLETE = [
        self::IDENTITY_KEY,
        self::SINCE_KEY,
        self::CREDENTIAL_VERSION_KEY,
        self::LADDER_KEY,
        self::SECOND_FACTOR_KEY,
        self::SECOND_FACTOR_METHOD_KEY,
        self::SECOND_FACTOR_IDENTITY_KEY,
        self::PASSKEY_CHALLENGE_KEY,
        self::PASSKEY_CHALLENGE_PURPOSE_KEY,
        self::PASSKEY_CHALLENGE_AT_KEY,
    ];

    /**
     * How long a pending second factor stays good for, in seconds (task T12).
     *
     * Ten minutes, measured from when the password was accepted and not from the
     * last request: this bounds how long the code screen is reachable, and an
     * activity-based window would let an attacker hold it open by guessing. How
     * many attempts it may make inside the window is task T18's ladder, which is a
     * different bound and not a replacement for this one.
     */
    public const int WINDOW_SECONDS = 600;

    /**
     * How long a passkey challenge stays good for, in seconds (task T13,
     * decision 0021 section 5).
     *
     * Five minutes: long enough for somebody to find a hardware key, plug it in
     * and touch it, and short enough that a challenge captured from a page is
     * worthless by the time it is replayed. The browser is given the same figure
     * as its `timeout` hint, but that hint is advisory and client-side; this is
     * the one that decides.
     */
    public const int PASSKEY_CHALLENGE_SECONDS = 300;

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
     *
     * ## Why the previous sign-in's pass is forgotten here
     *
     * `Session::regenerate()` defaults to `$destroy = false`: it rotates the
     * session **id** and migrates the data. So without the loop below, a pass
     * earned by one identity would survive into the next sign-in — and decision
     * 0021 section 6 makes that pass the thing which permits enrolling a further
     * factor, so a browser that had passed a factor as A could add a second
     * factor to B's account having typed only B's password. The keys are
     * forgotten explicitly rather than by `regenerate(destroy: true)`, which
     * would also throw away the CSRF token and anything an application put in
     * the session for its own reasons.
     *
     * ## The credential version comes off the row that was handed in
     *
     * Task T14 (decision 0023 section 7). {@see VerifyCredentials::verify()}
     * reads the identity row, compares the password, and then calls this — so
     * `$identity->credential_version` is the value as it stood **before** the
     * comparison, and this method deliberately does not read it again.
     *
     * That is the fail-closed direction. A password change or a factor reset
     * that commits while bcrypt is running leaves this session holding the *old*
     * version, which {@see CredentialVersion} then refuses. A fresh read here
     * would have stored the *new* version and handed the holder of the old
     * password a session that looked current.
     *
     * The key is not in {@see CLEARED_ON_BEGIN} because this overwrites it
     * unconditionally, on the line below.
     *
     * @param  string  $ladder  The wait ladder this attempt was charged against
     *                          (task T18). Written here so that a completed
     *                          sign-in clears that one and no other; see
     *                          {@see LADDER_KEY}. Overwritten unconditionally like
     *                          the three above, so a session that is beginning
     *                          again cannot clear the previous attempt's ladder.
     */
    public function begin(Identity $identity, string $ladder): void
    {
        $session = ($this->session)();

        // Before anything is written: a session id that was chosen by somebody
        // else must not become the session that holds a verified password.
        $session->regenerate();

        foreach (self::CLEARED_ON_BEGIN as $key) {
            $session->forget($key);
        }

        $session->put(self::IDENTITY_KEY, $identity->id);
        $session->put(self::SINCE_KEY, ($this->now)());
        $session->put(self::CREDENTIAL_VERSION_KEY, $identity->credential_version);
        $session->put(self::LADDER_KEY, $ladder);
    }

    /**
     * The wait ladder this sign-in was charged against, or null.
     *
     * Null for a session begun before this release, which simply means one ladder
     * is not cleared by one sign-in — fail closed in the direction that costs a
     * wait rather than the direction that buys guesses.
     */
    public function ladder(): ?string
    {
        $value = ($this->session)()->get(self::LADDER_KEY);

        return is_string($value) && $value !== '' ? $value : null;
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
     * The identity's credential version as it stood when this session's password
     * was accepted, or null (task T14).
     *
     * Raw, like {@see identityId()}: what the number means is
     * {@see CredentialVersion}'s question, and a null — a session written before
     * the column existed, or one that lost the key — is refused there rather than
     * waved through here.
     */
    public function credentialVersion(): ?int
    {
        $value = ($this->session)()->get(self::CREDENTIAL_VERSION_KEY);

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
     * Record that this session has passed its second factor (tasks T12 and T13).
     *
     * The session is **not** regenerated again. Task T9 already rotated the id
     * when the password was accepted, a second rotation buys nothing, and the
     * pending state this is written beside has to survive.
     *
     * Three keys, not one: when, by what, and **for whom**. The identity is
     * written so that a pass can be read back only for the account that earned
     * it (decision 0021 section 6), which `begin()` already enforces by
     * forgetting the keys — this is the second lock on the same door, for a
     * session that reaches a reader some other way.
     *
     * This signs nobody in. Task T14 reads these marks and {@see IDENTITY_KEY}
     * together, and is the only thing that may call the guard.
     *
     * @param  string  $method  Which factor answered: `totp` or `passkey`.
     *                          Resolved on the server by the service that
     *                          verified it, never from input.
     */
    public function markSecondFactorVerified(string $method): void
    {
        $session = ($this->session)();

        $session->put(self::SECOND_FACTOR_KEY, ($this->now)());
        $session->put(self::SECOND_FACTOR_METHOD_KEY, $method);
        $session->put(self::SECOND_FACTOR_IDENTITY_KEY, $this->identityId());
    }

    /**
     * When this session passed its second factor, as a Unix timestamp, or null.
     *
     * Null unless the pass was earned by the identity this session is pending
     * for. A pass for anybody else is not a pass here.
     */
    public function secondFactorVerifiedAt(): ?int
    {
        if (! $this->passIsCurrent()) {
            return null;
        }

        $value = ($this->session)()->get(self::SECOND_FACTOR_KEY);

        return is_int($value) ? $value : null;
    }

    /**
     * Which factor this session passed, or null.
     *
     * Null on the same terms as {@see secondFactorVerifiedAt()}.
     */
    public function secondFactorMethod(): ?string
    {
        if (! $this->passIsCurrent()) {
            return null;
        }

        $value = ($this->session)()->get(self::SECOND_FACTOR_METHOD_KEY);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Issue a passkey challenge for one purpose, replacing any previous one
     * (task T13, decision 0021 section 5).
     *
     * One challenge per session. Each page load replaces the previous one, so a
     * second tab invalidates the first — a per-tab store would mean a tab
     * identifier from the client deciding which challenge is valid, which is
     * exactly the kind of claim AGENTS.md rule 17 refuses.
     *
     * @param  string  $challenge  Raw bytes from the caller's CSPRNG.
     * @param  string  $purpose  `create` or `get`.
     */
    public function issuePasskeyChallenge(string $challenge, string $purpose): void
    {
        $session = ($this->session)();

        $session->put(self::PASSKEY_CHALLENGE_KEY, base64_encode($challenge));
        $session->put(self::PASSKEY_CHALLENGE_PURPOSE_KEY, $purpose);
        $session->put(self::PASSKEY_CHALLENGE_AT_KEY, ($this->now)());
    }

    /**
     * Take the challenge for this purpose and forget it, whatever happens next.
     *
     * **Consumed before verification**, which is the point: a challenge left
     * standing after a failed ceremony is a challenge somebody can grind
     * signatures against. Null when there is none, when it was issued for the
     * other purpose, or when it is older than {@see PASSKEY_CHALLENGE_SECONDS} —
     * and the keys are forgotten in every one of those cases too.
     */
    public function takePasskeyChallenge(string $purpose): ?string
    {
        $session = ($this->session)();

        $stored = $session->get(self::PASSKEY_CHALLENGE_KEY);
        $storedPurpose = $session->get(self::PASSKEY_CHALLENGE_PURPOSE_KEY);
        $issuedAt = $session->get(self::PASSKEY_CHALLENGE_AT_KEY);

        $session->forget(self::PASSKEY_CHALLENGE_KEY);
        $session->forget(self::PASSKEY_CHALLENGE_PURPOSE_KEY);
        $session->forget(self::PASSKEY_CHALLENGE_AT_KEY);

        if (! is_string($stored) || $stored === '' || $storedPurpose !== $purpose || ! is_int($issuedAt)) {
            return null;
        }

        if (($this->now)() - $issuedAt > self::PASSKEY_CHALLENGE_SECONDS) {
            return null;
        }

        $decoded = base64_decode($stored, true);

        return is_string($decoded) && $decoded !== '' ? $decoded : null;
    }

    /**
     * Whether the recorded pass is this session's, for this identity, now.
     *
     * Three things have to hold, and each closes a different hole:
     *
     *  - the session is **still pending** ({@see isPending()}), so a pass does not
     *    outlive the window its password opened. Without this a browser left open
     *    past ten minutes would still count as having proved a factor, which is
     *    what decision 0021 section 6 permits enrolling another factor on;
     *  - there **is** a pending identity;
     *  - the pass **names** that identity, so one earned as somebody else cannot
     *    travel into this sign-in. `begin()` already forgets it; this is the
     *    second lock on the same door.
     *
     * No pass, an expired pass and a pass for somebody else all answer the same
     * way, because to every caller they mean the same thing: this session has not
     * passed a factor.
     */
    private function passIsCurrent(): bool
    {
        if (! $this->isPending()) {
            return false;
        }

        $identityId = $this->identityId();

        if ($identityId === null) {
            return false;
        }

        return ($this->session)()->get(self::SECOND_FACTOR_IDENTITY_KEY) === $identityId;
    }

    /**
     * Turn a pending session into a signed-in one's record of how it was opened
     * (task T14).
     *
     * Called by {@see SignInSession} after the guard, and by nothing else.
     *
     * The two facts worth keeping — when the factor was passed and which one it
     * was — are read through the ordinary readers **before** anything is
     * forgotten, so the identity binding of decision 0021 section 6 is applied
     * one last time: a pass that would not have been returned to a caller is not
     * carried into the signed-in session either. They are then written under
     * {@see FACTOR_AT_KEY} and {@see FACTOR_METHOD_KEY}, and the whole pending
     * state goes.
     *
     * The session id is **not** rotated here. `SessionGuard::login()` has
     * already done it — `updateSession()` calls `regenerate(true)`, which
     * destroys the stored record, mints a new id and replaces the CSRF token
     * while keeping the session data — so this is the third rotation of one
     * sign-in and a fourth would buy nothing. Keeping the data is why the keys
     * below still have to be forgotten by hand: `regenerate()` is not
     * `invalidate()`.
     */
    public function completed(): void
    {
        $session = ($this->session)();

        $at = $this->secondFactorVerifiedAt();
        $method = $this->secondFactorMethod();

        foreach (self::CLEARED_ON_COMPLETE as $key) {
            $session->forget($key);
        }

        if ($at !== null) {
            $session->put(self::FACTOR_AT_KEY, $at);
        }

        if ($method !== null) {
            $session->put(self::FACTOR_METHOD_KEY, $method);
        }
    }

    /**
     * Carry a factor pass that happened **on another host** into this session
     * (Phase 2 deliverable 3, decision 0024 section 10, task T10).
     *
     * Called by {@see SignInSession::completeFromHandoff()} before the guard,
     * and by nothing else.
     *
     * The handoff signs somebody in on a practice host, where no second factor
     * was ever passed and no pending session ever existed: the factor was passed
     * minutes earlier on a central host, and the token row carried the two facts
     * across. So this writes the same two keys {@see completed()} writes, from
     * values a caller supplies rather than from the pending state.
     *
     * It is here and not in `Identity\HandoffSession`, which owns the handoff's
     * own keys, because `ots.factor_*` is **this** class's vocabulary: decision
     * 0022 section 1's sweep pins those literals to this file, and task T17 will
     * read them through {@see factorPassedAt()} and {@see factorMethod()}
     * wherever the session is. A second writer spelling the same keys would be
     * the thing that sweep exists to stop.
     *
     * No window and no binding are applied, and none can be: the pass is a fact
     * the server recorded on a landlord row it wrote, not a claim this session
     * is making. A null is written as nothing rather than as a null, so that
     * {@see factorPassedAt()} cannot start answering "passed at no time".
     *
     * @param  int|null  $at  When the factor was passed, as a Unix timestamp.
     * @param  string|null  $method  Which kind of factor it was, never which
     *                               credential.
     */
    public function adoptFactorPass(?int $at, ?string $method): void
    {
        $session = ($this->session)();

        if ($at !== null) {
            $session->put(self::FACTOR_AT_KEY, $at);
        }

        if ($method !== null && $method !== '') {
            $session->put(self::FACTOR_METHOD_KEY, $method);
        }
    }

    /**
     * When the factor that opened this signed-in session was passed, or null.
     *
     * No binding and no window: this session is not pending any more, and the
     * value is a fact about how it was opened rather than a capability. Task
     * T17 is what decides how old is too old for a sensitive action.
     */
    public function factorPassedAt(): ?int
    {
        $value = ($this->session)()->get(self::FACTOR_AT_KEY);

        return is_int($value) ? $value : null;
    }

    /**
     * Which factor opened this signed-in session, or null.
     */
    public function factorMethod(): ?string
    {
        $value = ($this->session)()->get(self::FACTOR_METHOD_KEY);

        return is_string($value) && $value !== '' ? $value : null;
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
