<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use OpenTibbStack\Core\Enums\AccountType;
use OpenTibbStack\Core\Models\Landlord\Identity;

/**
 * Whether an account type may sign in at all (decision 0004, MASTERPLAN Phase 2
 * deliverable 2, tasks T9 and T14).
 *
 * Patient and third-party accounts are created from Phase 2 and get their
 * screens in Phase 9, so they are refused, and the refusal is identical to
 * every other one.
 *
 * ## Why it is a class and not a method on two services
 *
 * Task T9 kept this rule as a private method on {@see VerifyCredentials}, which
 * was right while the password was the only gate. Task T14 adds a second moment
 * that has to ask the same question — the account type is re-checked when the
 * sign-in is completed, because a pending session can outlive the facts it was
 * opened on — and decision 0020's rule for coders is explicit: "Do not add a
 * second account-type check for the second factor. `VerifyCredentials` decides
 * who may sign in, in one place (decision 0004)." Two callers of one class is
 * that one place; a copied `match` in {@see SignInSession} would not be.
 *
 * It is deliberately **not** a predicate on `AccountType`. "Account type decides
 * how someone signs in. Role decides what they can do. Never use one as a
 * shortcut for the other" — and a predicate on the enum would invite a caller to
 * decide locally, which is how a check ends up in the UI only (AGENTS.md rule
 * 16). Task T15's suspension refusal has one place to go.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class MaySignIn
{
    /**
     * Whether this account may reach a sign-in at all.
     *
     * The row is read from the landlord database by the caller and is never a
     * claim from a request (AGENTS.md rule 17).
     */
    public function permits(Identity $identity): bool
    {
        return match ($identity->account_type) {
            AccountType::PracticeUser, AccountType::PlatformAdmin => true,
            AccountType::Patient, AccountType::ThirdParty => false,
        };
    }
}
