<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use OpenTibbStack\Core\Access\TenantMembership;
use OpenTibbStack\Core\Models\Landlord\Identity;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantWorkStates;

/**
 * Whether this person may enter this practice (Phase 2 deliverable 3, decision
 * 0024 section 7, task T10).
 *
 * One class, asked twice: when the handoff token is issued, on a central host,
 * and again when it is exchanged, on the practice host, under a lock on the
 * identity row. Two moments, one rule — because the gap between them is a
 * network round trip through a browser, and in that gap an operator can suspend
 * a practice, revoke a membership, reset an account or take its password away.
 *
 * Four questions, and every one of them is answered from a landlord row that the
 * server read, never from anything the request carried (AGENTS.md rule 17):
 *
 *  1. **May this row be signed in at all** — {@see SignableIdentity}: the account
 *     still has a password, still holds a confirmed second factor, and is of a
 *     type that may sign in ({@see MaySignIn}, the one place that rule lives).
 *  2. **Does the membership exist** — {@see TenantMembership}, the landlord-side
 *     half of resolving access, which task T7 already asks first, before any
 *     grant row in a tenant database is read.
 *  3. **Does the practice serve requests** — `active` or `read-only`, through
 *     {@see TenantWorkStates::permitsRequests()}. A `read-only` practice is
 *     entered normally and refuses the writes, which is a different half of
 *     decision 0008.
 *  4. **Is the credential version unchanged** — {@see CredentialVersion}, at the
 *     exchange only, compared under a lock against the number the token row
 *     recorded when it was issued.
 *
 * ## Why the type and the factor are re-checked here at all
 *
 * A token is only ever issued from a session the guard already holds, and the
 * guard was only reached through {@see SignInSession::complete()}, which refuses
 * an account with no confirmed factor. So question 1 looks redundant, and it is
 * not: the central session outlives the facts it was opened on exactly as a
 * pending session does, and a sign-in completed an hour ago says nothing about
 * now. Checking it here is what makes MASTERPLAN's "a practice user without MFA
 * cannot reach tenant data" true of the *practice* side rather than only of the
 * central one, and it is cheap — two indexed reads on rows this path is reading
 * anyway.
 *
 * ## It returns a bool, and never a reason
 *
 * Every refusal is the same: no such membership, somebody else's membership, an
 * account type that may not sign in, an account with no password, an account
 * with no factor, a suspended practice, an exited practice, a stale credential
 * version. A reason handed to a caller is a reason a template eventually renders,
 * and a different sentence per cause is how a stranger learns which practices
 * exist and who belongs to them (decision 0024 section 8). `suspended` and
 * `exited` in particular answer identically, and neither names the practice
 * (decision 0015).
 *
 * Internal (decision 0014 section 3).
 */
final readonly class HandoffAdmission
{
    public function __construct(
        private SignableIdentity $signable,
        private TenantMembership $memberships,
        private CredentialVersion $version,
    ) {}

    /**
     * Whether a token may be issued for this pairing, on a central host.
     *
     * Three of the four questions. The credential version is not compared here
     * because there is nothing yet to compare it against: this is the moment it
     * is **recorded**, off the same row this method was handed, so that the
     * exchange can tell whether it moved.
     *
     * @param  Identity  $identity  Read fresh from the landlord database.
     * @param  Tenant  $tenant  Read fresh from the landlord database, with no
     *                          cache, as every other admission point in OTS reads
     *                          a tenant row for its own unit of work.
     */
    public function permitsIssue(Identity $identity, Tenant $tenant): bool
    {
        return $this->core($identity, $tenant);
    }

    /**
     * Whether a token may be spent for this pairing, on the practice host.
     *
     * All four questions, the credential version first, and **this method must
     * be called with a landlord transaction already open**: it reads the identity
     * row under `FOR UPDATE`, and a locking read outside a transaction is
     * released immediately and decides nothing (the point
     * {@see AddIdentityMembership} makes about the tenant row).
     *
     * The version is first because the lock it takes is the lock everything else
     * in that transaction runs under, which is decision 0023 section 6's one lock
     * order across the whole identity path: the identity row before any factor,
     * code or token row.
     *
     * @param  int  $recordedVersion  What `identities.credential_version` held
     *                                when the token was issued, read off the
     *                                token row the server wrote and never off a
     *                                request.
     */
    public function permitsExchange(Identity $identity, Tenant $tenant, int $recordedVersion): bool
    {
        $identityId = $identity->getKey();

        if (! is_int($identityId)) {
            return false;
        }

        // The identity row first, under FOR UPDATE, before anything else in this
        // transaction is read (decision 0023 section 6).
        if (! $this->version->matchesLocked($identityId, $recordedVersion)) {
            return false;
        }

        return $this->core($identity, $tenant);
    }

    /**
     * The three questions both moments ask, in one place so that neither can
     * drift.
     */
    private function core(Identity $identity, Tenant $tenant): bool
    {
        if (! $this->signable->permits($identity)) {
            return false;
        }

        if (! TenantWorkStates::permitsRequests($tenant->state)) {
            return false;
        }

        $identityId = $identity->getKey();
        $tenantId = $tenant->getKey();

        if (! is_int($identityId) || (! is_int($tenantId) && ! is_string($tenantId))) {
            return false;
        }

        return $this->memberships->exists($identityId, $tenantId);
    }
}
