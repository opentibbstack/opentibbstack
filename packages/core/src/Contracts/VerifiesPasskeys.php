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
 * Enrols and checks a passkey for the session that is waiting for a second
 * factor (Phase 2 deliverable 5, decision 0021, task T13).
 *
 * The published way in to passkeys, and the only part of them an application may
 * name. The implementation, `OpenTibbStack\Core\Identity\VerifyPasskey`, is a
 * core internal (decision 0014 section 3), and so are the table, the session
 * keys, the ceremony parameters and the audit actions.
 *
 * ## A separate contract from the time-based one, deliberately
 *
 * Not a widened {@see VerifiesSecondFactor}: that interface is published surface
 * and widening it is a breaking change needing a proposal (decision 0014
 * section 2). The two factors also differ in shape — a time-based enrolment hands
 * back a secret and a provisioning URI, a passkey ceremony hands back an options
 * document and takes back a signed response — so one interface covering both
 * would be two interfaces wearing one name.
 *
 * ## Everything crossing this boundary is a JSON string
 *
 * Not an array shape and not a value object. The WebAuthn options and response
 * structures belong to the specification and to the library behind
 * `OpenTibbStack\Core\Identity\PasskeyCeremonies`, neither of which OTS controls,
 * and a structure in a published signature is a structure OTS would have to
 * version (decision 0021 section 2). A JSON string is also exactly what the page
 * needs: it is handed to the browser unchanged.
 *
 * ## Every method acts on the session, and takes no identity
 *
 * Which account is being enrolled or checked is read on the server from the
 * "password verified, second factor pending" state that
 * `OpenTibbStack\Core\Identity\PendingSecondFactor` holds, and only while that
 * state is inside its window. There is no identity parameter anywhere below: a
 * caller that could name an account could name somebody else's (AGENTS.md
 * rule 17).
 *
 * ## What a true answer means, and what it does not
 *
 * The ceremony verified and the session has been marked as having passed its
 * second factor. It does **not** mean anybody is signed in: there is no
 * `Auth::login()` in task T9, T12 or T13, so `$request->user()` stays null and
 * every access rule task T7 built still refuses. Task T14 is the task that reads
 * the marks and calls the guard.
 *
 * ## Refusals carry no reason, and answer in the same bytes
 *
 * A malformed body, a stale or missing challenge, a challenge issued for the
 * other ceremony, an unknown credential, a bad signature, a credential belonging
 * to somebody else and a regressed signature counter all answer `false`. No
 * reason reaches the caller, because a reason handed to a caller is a reason a
 * template will eventually render.
 */
interface VerifiesPasskeys
{
    /**
     * Whether this session's account holds at least one passkey.
     *
     * What a screen asks to decide whether to offer the passkey route. False
     * when there is no pending session at all, so a caller that asks without one
     * learns nothing.
     */
    public function isEnrolled(): bool;

    /**
     * Begin a registration ceremony, and return the creation options as JSON, or
     * null when there is nothing to enrol.
     *
     * Null means one of three things, and the caller does the same with all of
     * them: no pending session, this session may not enrol a factor (decision
     * 0021 section 6), or the account already holds the maximum number of
     * passkeys.
     *
     * Issues a fresh challenge and **replaces** any challenge this session held,
     * so a second tab invalidates the first.
     *
     * @return string|null A `PublicKeyCredentialCreationOptions` document as
     *                     JSON, ready to hand to `navigator.credentials.create()`
     *                     after the browser has decoded its base64url fields.
     */
    public function enrolmentOptions(): ?string;

    /**
     * Finish a registration ceremony.
     *
     * True: the response verified, the credential is stored and the session has
     * been marked as having passed its second factor. False: refused.
     *
     * @param  string  $response  The browser's JSON, exactly as it arrived.
     *                            Never logged, never put in a message, never
     *                            audited.
     * @param  string  $label  What the person called this device. Valid UTF-8, no
     *                         control characters, 1 to 64 characters; anything
     *                         else is refused like any other failure. Treated as
     *                         personal data from here on (decision 0021
     *                         section 4).
     */
    public function confirmEnrolment(#[SensitiveParameter] string $response, string $label): bool;

    /**
     * Begin an assertion ceremony, and return the request options as JSON, or
     * null when there is nothing to check.
     *
     * Null for no pending session and for an account holding no passkey.
     * Issues a fresh challenge, on the same terms as
     * {@see enrolmentOptions()}.
     */
    public function requestOptions(): ?string;

    /**
     * Check one assertion response.
     *
     * True: the ceremony verified, the signature counter advanced and the session
     * has been marked as having passed its second factor. False: refused.
     *
     * @param  string  $response  The browser's JSON, exactly as it arrived, on
     *                            the same terms as
     *                            {@see confirmEnrolment()}.
     */
    public function verify(#[SensitiveParameter] string $response): bool;
}
