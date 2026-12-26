<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Contracts;

/**
 * Which second-factor screen this pending session should see (Phase 2
 * deliverable 5, decision 0021 section 3, task T13).
 *
 * A sign-in screen has to send somebody somewhere, and from task T13 there is
 * more than one somewhere: an authenticator app, a passkey, or a page saying
 * neither can be used here. Which one is a server decision — it depends on what
 * the account holds, on whether passkeys are switched on, and on whether this is
 * the host the relying-party ID belongs to — and none of that may be worked out
 * in a template or read from a request (AGENTS.md rules 16 and 17).
 *
 * So core answers it and the application maps the answer to its own routes. The
 * implementation, `OpenTibbStack\Core\Identity\SecondFactorLanding`, is a core
 * internal (decision 0014 section 3), as is the enum it uses internally; what
 * crosses this boundary is one of the slugs below.
 *
 * ## Every method acts on the session, and takes no identity
 *
 * Which account is being routed is read on the server, from the "password
 * verified, second factor pending" state, and only while that state is inside its
 * window. There is no identity parameter anywhere: a caller that could name an
 * account could name somebody else's.
 *
 * With no pending session at all every method answers as though nothing were
 * enrolled — {@see DESTINATION_ENROL_TOTP} and `false` — because no route reaches
 * that far: the screens declare `ots.central:pending` and the middleware refuses
 * first.
 *
 * ## The slugs are a closed set and are versioned
 *
 * They are strings rather than an enum because an enum in `Core\Enums` is
 * published API and a frozen vocabulary (decision 0014 section 2), and this one
 * gained a case the moment task T14 shipped recovery codes
 * ({@see DESTINATION_RECOVERY}, proposal 0006). A caller must treat an
 * unrecognised value as "somewhere I do not serve" and refuse, never as a
 * default: a new destination is a screen that does not exist in the application
 * yet, and guessing would send somebody to the wrong one. That rule is what made
 * the addition safe: an application that has not been updated sends somebody to
 * the sign-in screen rather than to a plausible-looking wrong screen.
 */
interface ChoosesSecondFactor
{
    /**
     * Set up an authenticator app. The account holds no usable factor.
     */
    public const string DESTINATION_ENROL_TOTP = 'enrol-totp';

    /**
     * Type a code from an authenticator app.
     */
    public const string DESTINATION_TOTP = 'totp';

    /**
     * Use a passkey.
     */
    public const string DESTINATION_PASSKEY = 'passkey';

    /**
     * The account's passkey cannot be used on this host, because the
     * relying-party ID belongs to another central host. The page names that host
     * and does **not** redirect: the session cookie is host-only, so a redirect
     * between central hosts arrives with no pending session and sends somebody
     * who has just typed their password back to the form.
     */
    public const string DESTINATION_WRONG_HOST = 'wrong-host';

    /**
     * The account's only factor is a passkey, passkeys are switched off on this
     * installation, and the account holds at least one unused recovery code
     * (task T14, decision 0023, proposal 0006).
     *
     * It replaces {@see DESTINATION_UNAVAILABLE} in exactly that one row of the
     * table. With no unused code the dead end stands, and an operator reset
     * (`ots:reset-identity-factors`) is the way back.
     */
    public const string DESTINATION_RECOVERY = 'recovery';

    /**
     * The account's only factor is a passkey, passkeys are switched off on this
     * installation, and there is no unused recovery code either. There is nothing
     * this person can do from a password-only session; an operator runs
     * `ots:reset-identity-factors`.
     */
    public const string DESTINATION_UNAVAILABLE = 'unavailable';

    /**
     * Where this session should go, as one of the `DESTINATION_*` slugs.
     */
    public function destination(): string;

    /**
     * The host a passkey ceremony has to run on, for a page that names it.
     */
    public function canonicalHost(): string;

    /**
     * Whether this account holds a confirmed authenticator-app factor, for a page
     * offering that as the other route.
     */
    public function offersTotp(): bool;

    /**
     * Whether this account holds a passkey that could be used here, for a page
     * offering that as the other route.
     */
    public function offersPasskey(): bool;

    /**
     * Whether a passkey could be **added** here, for a page offering that after a
     * factor has already been passed.
     *
     * True only where passkeys can run at all and the account holds none; whether
     * this session is allowed to enrol one is decision 0021 section 6's question
     * and is answered when the ceremony is asked for, not here.
     */
    public function offersPasskeyEnrolment(): bool;

    /**
     * Whether this account can use a recovery code, for a page offering that as
     * the other route (task T14, decision 0023, proposal 0006).
     *
     * True when the account holds a confirmed factor of either kind **and** at
     * least one unused code. The confirmed-factor half matters: an account with
     * codes and no factor belongs on the enrolment screen, and a recovery code
     * must never stand in for enrolling one. It is a question about what to
     * render; the rule itself is enforced on the server by
     * {@see VerifiesRecoveryCodes::verify()}, so a page that offered the route
     * anyway would change nothing (AGENTS.md rule 16).
     *
     * Offered on the wrong-host page as well, so that nobody spends a code
     * because they opened the wrong address — that page can still be fixed by
     * opening the right one.
     */
    public function offersRecovery(): bool;

    /**
     * How many unused recovery codes this account holds, or null (task T14,
     * decision 0023 section 4).
     *
     * **Null** unless this pending session has passed a second factor **and**
     * matches the identity's credential version. Null rather than zero for a
     * session that has not earned the answer: zero is a fact about the account,
     * and a password alone does not entitle anybody to it. Null for a stale
     * session too, and that one is load bearing — an operator reset deletes the
     * codes and raises the version together, so a caller reading zero there would
     * mistake a reset account for one that merely needs new codes.
     *
     * **Zero means `CompletesSignIn::complete()` will refuse**: MFA is mandatory
     * for the two account types that may sign in, and the codes are part of
     * enrolment rather than an optional extra. That refusal is the one that leaves
     * the pending session standing, so a caller seeing zero sends the person back
     * to the second-factor page to create a set.
     *
     * A page shows the number only when three or fewer remain. Above that it is
     * noise.
     */
    public function recoveryCodesRemaining(): ?int;
}
