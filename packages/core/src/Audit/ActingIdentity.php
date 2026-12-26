<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Audit;

use Closure;
use Throwable;

/**
 * The identity an audit entry is about while the guard cannot say
 * (decision 0022 section 3, task T14).
 *
 * ## Why it exists
 *
 * Two entries are written at the exact moment the guard disagrees with the
 * truth:
 *
 *  - `identity.signed_in` is committed **before** `Auth::login()`, so that a
 *    landlord database which cannot be written leaves nobody signed in rather
 *    than somebody signed in with no entry (AGENTS.md rule 18). At that instant
 *    nothing is signed in, so {@see ActorResolver} would resolve `system` and a
 *    person's own sign-in would be the one act missing from "everything this
 *    account did", which decision 0016 names as the second query anybody asks.
 *  - `identity.signed_out` is written **after** the session is gone, for the
 *    opposite reason: refusing to sign somebody out because the audit log is
 *    unreachable would leave a verified session open. At that instant nothing
 *    is signed in either.
 *
 * ## Why it is not a way for a caller to choose an actor
 *
 * Decision 0016 says the actor is resolved by the framework and "a caller that
 * sets them can get them wrong". Three things keep that true:
 *
 *  - it takes an **int**, never an `Actor` and never a label, so the label is
 *    still built in one place ({@see Actor::user()}) and an email address cannot
 *    reach the column through here;
 *  - the id is read from the pending session on the server, never from input
 *    (AGENTS.md rule 17);
 *  - exactly one class calls {@see whileActingAs()},
 *    `OpenTibbStack\Core\Identity\SignInSession`, and
 *    `skeleton/tests/Architecture/ActingIdentityAllowlistTest.php` fails the
 *    check command if a second appears — the shape
 *    `TolerantAuditWriteAllowlistTest` set for the one tolerated audit write.
 *
 * ## Scope, and why it is restored rather than cleared
 *
 * {@see whileActingAs()} puts the previous value back in a `finally`, so a nested call
 * cannot leave a stale identity behind and a throw cannot leak one into the next
 * entry written in the same request. Set for the length of one audited write and
 * no longer.
 *
 * Not readonly: holding the current value is the whole job. It is a singleton
 * with no dependencies, which is what lets {@see ActorResolver} and
 * `SignInSession` both hold the same one without a construction cycle
 * (decision 0022 section 3).
 *
 * Internal (decision 0014 section 3).
 */
final class ActingIdentity
{
    /**
     * The identity the current audited write is about, or null.
     */
    private ?int $identityId = null;

    /**
     * Run this work with the audit actor pinned to one identity.
     *
     * Named for what it does rather than `during()`, which
     * `OpenTibbStack\Core\Tenancy\TenantWriteGate` already uses for its own
     * scoped-permission method: the allow-list test scans source files for the
     * call, and two unrelated methods with one name would make that scan a list
     * of exceptions.
     *
     * It returns nothing, and takes a closure that returns nothing. Every caller
     * writes an audit entry and wants no value back, and a generic return type
     * would only invite one — the point of the scope is the write that happens
     * inside it, not a result carried out of it.
     *
     * @param  int  $identityId  Resolved on the server from the pending state,
     *                           never from input.
     * @param  Closure(): void  $work
     *
     * @throws Throwable Whatever the work throws, after the previous value has
     *                   been restored.
     */
    public function whileActingAs(int $identityId, Closure $work): void
    {
        $previous = $this->identityId;

        $this->identityId = $identityId;

        try {
            $work();
        } finally {
            $this->identityId = $previous;
        }
    }

    /**
     * The identity the current audited write is about, or null when there is
     * none and the actor is resolved the ordinary way.
     */
    public function identityId(): ?int
    {
        return $this->identityId;
    }
}
