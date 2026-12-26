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
 * Works out who an audit entry is about, on the server (tasks T-A2 and T14).
 *
 * Four answers, in this order, and the order is the decision:
 *
 *  1. the identity the current audited write has been **pinned** to
 *     ({@see ActingIdentity}), which is how the two entries written while the
 *     guard cannot say — `identity.signed_in`, committed before the guard is
 *     called, and `identity.signed_out`, written after the session is gone —
 *     still name the account;
 *  2. a console process, which is a human at a terminal, labelled with the
 *     operating-system account it really runs as ({@see OsUser});
 *  3. a signed-in OTS account, whose id goes in `actor_id` and whose label is
 *     `identity:<id>` ({@see Actor::user()}, decision 0022 section 2);
 *  4. anything else is the application acting on its own.
 *
 * ## Why the console check stays ahead of the signed-in account
 *
 * A console process has no request and no session, so asking the guard there
 * answers nothing and costs a lookup. Reversing the two would also make the
 * actor depend on whatever a test last did, because the whole suite runs with
 * `runningInConsole()` true: a feature test that signed somebody in would change
 * the actor of entries written by an Artisan command in the same test. The
 * branch a feature test *does* reach without rebinding anything is the first
 * one, which is deliberate — it is the branch the sign-in path uses.
 *
 * ## Why the signed-in id arrives as a closure
 *
 * Reading it means asking Laravel's guard, and decision 0022 section 1 lets
 * exactly one class do that: `OpenTibbStack\Core\Identity\SignInSession`. The
 * closure `CoreServiceProvider` passes resolves that class and calls
 * `signedInIdentityId()` on it, so neither the provider nor this class names
 * the guard, the `auth()` helper or the `auth` binding, and the one-file
 * allow-list stays true.
 *
 * The closure is also what breaks the construction cycle. `AuditLog` holds this
 * class, this class would otherwise hold `SignInSession`, and `SignInSession`
 * holds `WritesAudit`, which is `AuditLog`. Because the closure is invoked at
 * write time and never while anything is being constructed, whichever of the
 * two is resolved first finishes building before the other is asked for.
 *
 * ## Failure and recursion
 *
 * The lookup is a query on the landlord database. If it fails the actor is
 * `system`: the audit `INSERT` runs on that same connection and will fail
 * honestly a moment later, so a fallback label here would almost never be
 * stored. It is not `unknown`, which decision 0016 reserves for an actor the
 * system cannot *name* rather than one it cannot look up.
 *
 * If resolving the actor ever causes an audited write of its own, the inner
 * resolve answers `system` instead of recursing. Nothing does that today —
 * `StatementPolicy` writes no audit entry — so this guards a model event or a
 * user provider a later phase adds.
 *
 * The actor is never taken from a caller or from input (AGENTS.md rule 17). A
 * request that could name its own actor could name somebody else's; the pinned
 * identity above is an `int` resolved on the server from the pending session,
 * never an `Actor` and never a label.
 *
 * Whether the process is a console one arrives as a closure rather than as the
 * application, so this class can be unit-tested without booting one.
 *
 * Not readonly: the re-entrancy flag is state, and it is the only state here.
 */
final class ActorResolver
{
    /**
     * Whether this resolver is already working out an actor.
     */
    private bool $resolving = false;

    /**
     * @param  Closure(): bool  $runningInConsole
     * @param  Closure(): ?int  $signedInIdentityId
     */
    public function __construct(
        private readonly OsUser $osUser,
        private readonly Closure $runningInConsole,
        private readonly ActingIdentity $acting,
        private readonly Closure $signedInIdentityId,
    ) {}

    public function resolve(): Actor
    {
        if ($this->resolving) {
            return Actor::system();
        }

        $pinned = $this->acting->identityId();

        if ($pinned !== null) {
            return Actor::user($pinned);
        }

        if (($this->runningInConsole)()) {
            return Actor::cli($this->osUser->label());
        }

        $identityId = $this->signedIn();

        return $identityId === null ? Actor::system() : Actor::user($identityId);
    }

    /**
     * The signed-in account's id, or null for nobody and for a lookup that
     * failed.
     */
    private function signedIn(): ?int
    {
        $this->resolving = true;

        try {
            return ($this->signedInIdentityId)();
        } catch (Throwable) {
            // Swallowed and not reported, which is deliberate twice over. The
            // closure the provider passes already catches and reports its own
            // failure and answers null, so nothing reaches here in a shipped
            // installation; and if a closure did throw, the audit `INSERT` that
            // is about to run on the same connection reports that outage with a
            // driver diagnosis a moment later. One outage reported once per
            // entry is noise, and this class has no application to report
            // through in a unit test.
            return null;
        } finally {
            $this->resolving = false;
        }
    }
}
