<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Models\Landlord\Identity;

/**
 * Whether this pending session was opened before the account's credentials
 * changed (Phase 2 deliverable 5, decision 0023 section 7, task T14).
 *
 * One rule, in one place, asked by four services and by the landing decision.
 *
 * ## What it closes
 *
 * Taking a password away is not enough. A pending second-factor session is good
 * for {@see PendingSecondFactor::WINDOW_SECONDS}, and during those ten minutes
 * somebody who learned the old password can still enrol a factor, create
 * recovery codes or ask to finish signing in — so an operator who has just reset
 * the account has not yet taken it back. `identities.credential_version` is
 * raised by `ots:set-identity-password` and by `ots:reset-identity-factors`,
 * {@see PendingSecondFactor::begin()} records what it saw, and this class is what
 * compares the two.
 *
 * ## The version `begin()` stored is the pre-comparison one
 *
 * {@see VerifyCredentials::verify()} reads the identity row, compares the
 * password, and only then calls `begin($identity)` — which takes the version off
 * **that instance** and never from a fresh read. So a password change or a reset
 * committing while bcrypt is running leaves the session holding the *old*
 * version, and every step below refuses it. A fresh read afterwards would have
 * stored the new version and handed the holder of the old password a session
 * that looked current.
 *
 * ## Two forms, and when each is right
 *
 * {@see matchesPending()} is a plain read, for a step that only renders.
 * {@see matchesPendingLocked()} reads the identity row under `FOR UPDATE` and
 * **must** be called with a landlord transaction already open: a locking read
 * outside a transaction is released immediately and decides nothing (the point
 * {@see AddIdentityMembership} makes about the tenant row). Every step that
 * writes uses the locked form, inside the transaction that does the write, so
 * the check cannot be won by a request that arrives between the comparison and
 * the write.
 *
 * Decision 0023 section 7 lists every caller. Showing the time-based secret is
 * one of them and uses the **locked** form, because the enrolment screen inserts
 * the factor row on its first call: a plain read would let a stale session racing
 * a reset plant a secret it knows, which the real person is then shown and adds
 * to their authenticator app.
 *
 * ## Fail closed, one answer for every cause
 *
 * False for a session holding no version at all, for an identity row that is
 * gone, and for two numbers that differ. A session that cannot say which version
 * it saw is refused — which is also what happens to every session that is pending
 * when the migration adding the column runs.
 *
 * Internal (decision 0014 section 3). Nothing outside core asks it; the screens
 * see only the `null` or `false` the published contracts return.
 */
final readonly class CredentialVersion
{
    public function __construct(
        private PendingSecondFactor $pending,
        private DatabaseManager $databaseManager,
    ) {}

    /**
     * Whether this session's recorded version still matches the stored row.
     *
     * A plain read. For a step that renders and stores nothing.
     */
    public function matchesPending(): bool
    {
        $identityId = $this->pending->activeIdentityId();

        if ($identityId === null) {
            return false;
        }

        return $this->matches($this->storedVersion($identityId, locking: false));
    }

    /**
     * The same comparison, with the identity row read under `FOR UPDATE`.
     *
     * Must be called with a landlord transaction already open.
     *
     * @param  int  $identityId  Resolved on the server by the caller, from the
     *                           pending state, never from input (AGENTS.md rule
     *                           17). It is passed in rather than read again here
     *                           because the caller has already resolved it and
     *                           two reads could disagree.
     */
    public function matchesPendingLocked(int $identityId): bool
    {
        if ($this->pending->activeIdentityId() !== $identityId) {
            return false;
        }

        return $this->matches($this->storedVersion($identityId, locking: true));
    }

    /**
     * The version this row holds right now, read under `FOR UPDATE` (task T10).
     *
     * Not a comparison: this is the read that **records** a version, for the
     * handoff token row that a later exchange compares against
     * ({@see matchesLocked()}). It is here rather than in the caller so that one
     * class owns every read of `identities.credential_version`, and because the
     * lock it takes is the lock decision 0023 section 6 requires a transaction on
     * the identity path to take first.
     *
     * Must be called with a landlord transaction already open.
     *
     * @return int|null Null when the row is gone, which the caller answers as a
     *                  refusal.
     */
    public function lockedVersion(int $identityId): ?int
    {
        return $this->storedVersion($identityId, locking: true);
    }

    /**
     * The same locking comparison, against a number the **server** recorded
     * rather than one a session claims (Phase 2 deliverable 3, decision 0024
     * section 7, task T10).
     *
     * The handoff needs this comparison on a practice host, where there is no
     * pending session at all: what it compares is the number
     * `Identity\HandoffTokens` wrote onto the token row when the token was
     * issued. That number came off the identity row the server had just read, so
     * AGENTS.md rule 17 is satisfied by where it comes from rather than by this
     * method distrusting it.
     *
     * It is a sibling of {@see matchesPendingLocked()} and not a widening of it,
     * deliberately: that method's contract is "read through the pending session,
     * never from input", and a parameter that let a caller supply the recorded
     * number would have taken that guarantee away from the four callers decision
     * 0023 section 7 lists.
     *
     * Must be called with a landlord transaction already open, for the reason the
     * class docblock gives.
     *
     * @param  int  $identityId  Resolved on the server by the caller.
     * @param  int  $recorded  What the row held when the token was issued.
     */
    public function matchesLocked(int $identityId, int $recorded): bool
    {
        $stored = $this->storedVersion($identityId, locking: true);

        return $stored !== null && $stored === $recorded;
    }

    /**
     * Compare what the session recorded against what the row holds.
     */
    private function matches(?int $stored): bool
    {
        $recorded = $this->pending->credentialVersion();

        return $recorded !== null && $stored !== null && $recorded === $stored;
    }

    /**
     * The stored version, or null when the row is gone.
     *
     * Through the connection's query builder and not the model: one column of one
     * row by primary key, with no casts, no events and no hydration — and
     * `lockForUpdate()` reached on a builder rather than on a model, which is
     * what the two writing shapes in this package already do.
     */
    private function storedVersion(int $identityId, bool $locking): ?int
    {
        $query = $this->landlord()->table(Identity::TABLE)->where('id', $identityId);

        if ($locking) {
            $query->lockForUpdate();
        }

        $value = $query->value('credential_version');

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : null);
    }

    private function landlord(): Connection
    {
        return $this->databaseManager->connection(LandlordMigrations::CONNECTION);
    }
}
