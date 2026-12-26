<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

/**
 * Whether this pending session may enrol a second factor at all (Phase 2
 * deliverable 5, decision 0021 section 6, task T13).
 *
 * One rule, in one place, asked by both factor services:
 *
 *  - the identity holds **no confirmed factor of either kind**, or
 *  - **this** pending session has already passed a second factor.
 *
 * ## What it closes
 *
 * Until task T13 each factor only guarded its own kind: `VerifyTotp` refused to
 * re-confirm a confirmed time-based factor, and nothing looked across. So a
 * password holder could add a passkey to an account already protected by an
 * authenticator app, or an authenticator app to an account protected by a
 * passkey — a second factor added by somebody who only ever proved the first,
 * which is the one thing a second factor exists to prevent. Both directions are
 * refused here, and both are tested.
 *
 * ## An unconfirmed time-based enrolment may be finished only while this rule
 * still allows it
 *
 * A row with a null `confirmed_at` is a secret that was shown and never
 * confirmed. It confers nothing, so it is not a "confirmed factor" and does not
 * close the door on the enrolment it belongs to — otherwise somebody who
 * abandoned a setup halfway would be locked out of finishing their own.
 *
 * Task T14 narrowed that, and the narrowing is deliberate rather than a side
 * effect (decision 0023 section 8). Decision 0021 section 6 said such an
 * enrolment "may **always** be finished", and {@see VerifyTotp} read that
 * literally: an unconfirmed row was let through without asking this class at
 * all. So an account that gained a passkey after abandoning a setup could still
 * have that setup finished by somebody holding only the password, which turns
 * the exemption into a bypass. From task T14 this rule is asked at **every**
 * time-based enrolment step — creating the row, showing an existing unconfirmed
 * row, and confirming it — each time under a lock on the identity row, and
 * storing a passkey deletes any unconfirmed row in the same transaction. An
 * abandoned setup can therefore still be finished, but only while the account
 * holds no confirmed factor or this session has passed one, which is the rule
 * the rest of this class states.
 *
 * ## The pass must belong to this identity
 *
 * {@see PendingSecondFactor::secondFactorVerifiedAt()} already returns null for a
 * pass earned by another identity and for a stale pending session, so this class
 * asks it and nothing else. The binding is not re-implemented here: one reader,
 * one rule.
 *
 * Internal (decision 0014 section 3). Nothing outside core asks it; the two
 * controllers see only the `null` or `false` the published contracts return.
 */
final readonly class SecondFactorEnrolment
{
    public function __construct(private PendingSecondFactor $pending) {}

    /**
     * Whether this identity may enrol a further factor from this session.
     *
     * @param  int  $identityId  Resolved on the server from the pending state,
     *                           never from input (AGENTS.md rule 17).
     */
    public function permits(int $identityId): bool
    {
        if ($this->pending->secondFactorVerifiedAt() !== null) {
            // This sign-in already proved a factor, so adding another is the
            // account holder adding one. The pass is bound to the identity and
            // to the window by the reader above.
            return true;
        }

        return ! $this->holdsAConfirmedFactor($identityId);
    }

    /**
     * Whether this identity already holds a factor that can answer a challenge.
     *
     * Public because the landing decision asks the same question, and a second
     * copy of "what counts as enrolled" is a second thing to keep in step.
     */
    public function holdsAConfirmedFactor(int $identityId): bool
    {
        return $this->holdsAConfirmedTotp($identityId) || $this->holdsAPasskey($identityId);
    }

    /**
     * Whether this identity holds a **confirmed** time-based factor.
     *
     * An unconfirmed row is not one: see the class docblock.
     */
    public function holdsAConfirmedTotp(int $identityId): bool
    {
        $factor = TotpFactor::query()->where('identity_id', $identityId)->first();

        return $factor instanceof TotpFactor && $factor->isConfirmed();
    }

    /**
     * Whether this identity holds at least one passkey.
     *
     * There is no unconfirmed state for a passkey: a row exists only after a
     * ceremony has been verified, so every row counts.
     */
    public function holdsAPasskey(int $identityId): bool
    {
        return PasskeyFactor::query()->where('identity_id', $identityId)->first() instanceof PasskeyFactor;
    }
}
