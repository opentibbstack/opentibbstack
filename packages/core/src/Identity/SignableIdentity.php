<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use OpenTibbStack\Core\Models\Landlord\Identity;

/**
 * Whether this row may be signed in at all, at the moment the guard would be
 * called (Phase 2 deliverables 3 and 5, decisions 0004 and 0024, tasks T14 and
 * T10).
 *
 * Three facts, read off the row and the factor tables rather than off a session,
 * because a session is a claim and not a fact (AGENTS.md rule 17):
 *
 *  - the account still has a password — `identities.password` is nullable for an
 *    account that has been invited and not set one, and
 *    `ots:reset-identity-factors` takes it away in the same transaction as the
 *    factors (decision 0023's "why a reset leaves the account with no password");
 *  - the account still holds a confirmed factor of either kind, through
 *    {@see SecondFactorEnrolment}, which owns that rule;
 *  - the account type may sign in at all, through {@see MaySignIn}, which owns
 *    that one (decision 0020's rule for coders: "Do not add a second
 *    account-type check").
 *
 * ## Why it is a class and not a private method
 *
 * It was `SignInSession::stillSignable()` from task T14, which was right while
 * finishing a pending sign-in was the only moment that asked. Task T10 adds a
 * second: a handoff token is admitted when it is issued and again when it is
 * exchanged, on a different host, minutes later, with no pending session in sight
 * ({@see HandoffAdmission}). The alternative was a second copy of three
 * conditions, and a second copy is how two moments start disagreeing about who
 * may sign in — which is the same argument {@see MaySignIn}'s own docblock makes
 * about the account-type rule it rescued from `VerifyCredentials`.
 *
 * The order is unchanged from task T14's, and nothing here reads a session, a
 * request or a tenant. It is one question about one landlord row.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class SignableIdentity
{
    public function __construct(
        private SecondFactorEnrolment $factors,
        private MaySignIn $maySignIn,
    ) {}

    /**
     * Whether this row may be signed in.
     *
     * @param  Identity  $identity  Read fresh from the landlord database by the
     *                              caller, never rebuilt from a session or from
     *                              input.
     */
    public function permits(Identity $identity): bool
    {
        $password = $identity->password;

        if (! is_string($password) || $password === '') {
            return false;
        }

        $identityId = $identity->getKey();

        if (! is_int($identityId)) {
            return false;
        }

        if (! $this->factors->holdsAConfirmedFactor($identityId)) {
            return false;
        }

        return $this->maySignIn->permits($identity);
    }
}
