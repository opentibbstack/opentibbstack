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
use SensitiveParameter;

/**
 * The session state the handoff carries, on both hosts (Phase 2 deliverable 3,
 * decision 0024, task T10).
 *
 * Every `ots.handoff_*` key is declared here and read here, and nowhere else.
 * `skeleton/tests/Architecture/GuardCallBoundaryTest.php` scans for the prefix
 * across all four source trees and fails the check command on a second file, in
 * exactly the shape it already pins the `ots.pending_*`, `ots.second_factor*`,
 * `ots.factor_*` and `ots.passkey_challenge*` keys to
 * {@see PendingSecondFactor}. The reason is the same one decision 0022 section 1
 * gives for those: a key read from a raw string is a key read without whatever
 * window and binding the class that owns it applies, and here the window is what
 * makes the handle safe.
 *
 * It is a class of its own rather than four more keys on `PendingSecondFactor`
 * because the two have nothing in common but the word session. A pending second
 * factor is central-host state about one half-finished sign-in; this is state on
 * **two different hosts in two different Redis key spaces**, written by one host
 * and read by the other, and conflating them would mean a reader of either having
 * to know which half applied where.
 *
 * ## Two hosts, four keys
 *
 * On a **central host**, one key:
 *
 *  - {@see TENANT_KEY} — the practice leg 1 resolved, so that leg 3 does not take
 *    it from a query (AGENTS.md rule 17). Forgotten when the token is issued, so a
 *    reload of leg 3 mints nothing.
 *
 * On the **practice host**, three:
 *
 *  - {@see HANDLE_KEY} — the browser handle. A **secret** while it is live: see
 *    below.
 *  - {@see HANDLE_AT_KEY} — when it was minted, which is what expires it.
 *  - {@see CENTRAL_KEY} — which central host sent this browser, so leg 2 sends it
 *    back to the one it has a session on. A central session cookie is host-only
 *    (`Tenancy\SessionCookieScope`), so somebody signed in on `ots.test` has no
 *    session on `auth.ots.test` and sending them to the wrong one signs them out
 *    in effect. The value is validated by the caller against the configured
 *    central hosts before it reaches here, so what is stored is never what
 *    arrived.
 *
 * ## The handle is a secret, and is treated as one
 *
 * Whoever learns a live handle can mint a token of their own bound to the browser
 * that holds it, and then make that browser spend it — which is the forced
 * sign-in the binding exists to stop. So the handle gets all three of the
 * protections a short-lived credential gets:
 *
 *  - **It expires**, on the same clamp as the token
 *    ({@see HandoffLifetime}). A handle older than that is read as absent.
 *  - **It is replaced on every leg 2**, so a browser that starts the handoff
 *    twice is bound by the second attempt and the first is dead.
 *  - **It is forgotten on every leg 4**, accepted or refused, so nothing stays
 *    live after a token has been presented against it.
 *
 * What is left, and decision 0024 section 3 states it: somebody who can read a
 * central host's access log **live**, inside that window, holds a usable handle.
 * That is a person who is already inside the platform's own logging.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class HandoffSession
{
    /**
     * The practice leg 1 resolved, on the central host's session.
     */
    public const string TENANT_KEY = 'ots.handoff_tenant';

    /**
     * The browser handle, on the practice host's session. A secret.
     */
    public const string HANDLE_KEY = 'ots.handoff_handle';

    /**
     * When the handle was minted, as a Unix timestamp.
     */
    public const string HANDLE_AT_KEY = 'ots.handoff_handle_at';

    /**
     * Which central host to send this browser back to.
     */
    public const string CENTRAL_KEY = 'ots.handoff_central';

    /**
     * @param  Closure(): Session  $session  The request's own session store, as a
     *                                       factory: this is a singleton and the
     *                                       store is per request — the shape
     *                                       {@see PendingSecondFactor} takes it
     *                                       in.
     * @param  Closure(): int  $now  The clock, as a Unix timestamp, so a test can
     *                               move it.
     */
    public function __construct(
        private Closure $session,
        private Closure $now,
        private HandoffLifetime $lifetime,
    ) {}

    /**
     * Remember which practice this handoff is for, on the central host.
     *
     * @param  int  $tenantId  Resolved on the server from a membership row, never
     *                         from input (AGENTS.md rule 17).
     */
    public function rememberTenant(int $tenantId): void
    {
        ($this->session)()->put(self::TENANT_KEY, $tenantId);
    }

    /**
     * The practice this handoff is for, or null when this session is not in one.
     */
    public function tenantId(): ?int
    {
        $value = ($this->session)()->get(self::TENANT_KEY);

        return is_int($value) ? $value : null;
    }

    /**
     * Forget the practice, so a reload of the issue leg mints nothing.
     */
    public function forgetTenant(): void
    {
        ($this->session)()->forget(self::TENANT_KEY);
    }

    /**
     * Mint a fresh browser handle on this practice host, and answer it.
     *
     * Replaces whatever was there, deliberately: a browser that starts the
     * handoff twice is bound by its second attempt, and the handle it was given
     * first stops working at that moment rather than when it expires.
     *
     * @param  string  $centralHost  Already validated by the caller against the
     *                               configured central hosts. Nothing here checks
     *                               it, and nothing here may: this class knows
     *                               about sessions and not about hosts.
     * @return non-empty-string
     */
    public function beginHandle(string $centralHost): string
    {
        $handle = HandoffCode::freshHandle();

        $session = ($this->session)();

        $session->put(self::HANDLE_KEY, $handle);
        $session->put(self::HANDLE_AT_KEY, ($this->now)());
        $session->put(self::CENTRAL_KEY, $centralHost);

        return $handle;
    }

    /**
     * The live browser handle this session holds, or null.
     *
     * Null for a session that holds none, for one whose handle is not a handle,
     * and for one whose handle is older than the configured lifetime. A stale
     * handle is not a handle: it is read as absent rather than compared and
     * refused, so that one answer covers both.
     */
    public function handle(): ?string
    {
        $session = ($this->session)();

        $handle = $session->get(self::HANDLE_KEY);
        $at = $session->get(self::HANDLE_AT_KEY);

        if (! is_string($handle) || ! HandoffCode::isHandle($handle) || ! is_int($at)) {
            return null;
        }

        return ($this->now)() - $at <= $this->lifetime->seconds() ? $handle : null;
    }

    /**
     * The central host this browser should be sent back to, or null.
     *
     * Only meaningful while a live handle is held; a caller that has not asked
     * {@see handle()} first is asking about a browser that is not in a handoff.
     */
    public function centralHost(): ?string
    {
        $value = ($this->session)()->get(self::CENTRAL_KEY);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Forget the handle, having presented a token against it.
     *
     * Called on every leg 4, accepted or refused: a handle that survived a
     * refusal would be a live secret somebody could keep guessing tokens
     * against, and a handle that survived an acceptance would be a live secret
     * with nothing left to bind.
     *
     * The central host is deliberately kept, because the refusal answer is a
     * redirect to it and that is decided after this is called — and, on an
     * accepted exchange, because the sign-out control on the practice page needs
     * it later ({@see rememberCentralHost()}).
     *
     * Nothing here ends a session. Ending one is
     * {@see SignInSession::signOut()}'s, and it invalidates the whole store,
     * which takes every key above with it.
     */
    public function forgetHandle(): void
    {
        $session = ($this->session)();

        $session->forget(self::HANDLE_KEY);
        $session->forget(self::HANDLE_AT_KEY);
    }

    /**
     * Write the central host back onto a session the exchange has just replaced.
     *
     * An exchange that finds **somebody else** signed in on this practice host
     * ends that session first ({@see SignInSession::completeFromHandoff()}), and
     * `invalidate()` takes {@see CENTRAL_KEY} with it — so the browser that has
     * just entered would have nothing left to say where it came from, and the
     * sign-out control on the practice page would send it to the canonical
     * central host instead of the one it holds a session on. That is a sign-out
     * which drops somebody on a host where they are a stranger.
     *
     * So the host is written again, after the exchange and from the value that
     * was resolved **before** it — the same validated host {@see beginHandle()}
     * stored, never one that arrived with this request.
     *
     * @param  string  $centralHost  Already validated by the caller against the
     *                               configured central hosts, as
     *                               {@see beginHandle()} requires.
     */
    public function rememberCentralHost(string $centralHost): void
    {
        ($this->session)()->put(self::CENTRAL_KEY, $centralHost);
    }

    /**
     * Whether a submitted value equals the live handle, in constant time.
     *
     * The comparison is here rather than in the caller so that the handle never
     * has to be handed out to be checked. `hash_equals` and not `===`, because
     * the two values are a secret and something a request supplied — the reason
     * `Console\SetIdentityPasswordCommand`, `Identity\PasskeyCeremonies` and
     * `Identity\VerifyTotp` each give for the same call.
     *
     * False when this session holds no live handle, so a caller cannot pass an
     * empty string and match.
     */
    public function handleMatches(#[SensitiveParameter] string $submitted): bool
    {
        $held = $this->handle();

        return $held !== null && hash_equals($held, $submitted);
    }
}
