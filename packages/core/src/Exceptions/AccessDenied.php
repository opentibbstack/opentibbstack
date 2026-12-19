<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Exceptions;

use RuntimeException;

/**
 * A signed-in person reached a route whose permission they do not hold
 * (Phase 2 deliverable 10, task T7).
 *
 * The one refusal on the access path that is answered with 403 rather than with
 * the neutral not-found page, and the reason is who is being answered: a request
 * that gets this far is signed in, holds a membership of this practice, and is
 * short one permission. Telling that person that the address exists reveals
 * nothing they could not learn from the navigation of the practice they already
 * belong to, and answering them with "not found" would send a colleague to the
 * wrong question — the address, rather than their access.
 *
 * Every other refusal — no identity, no current tenant, a central screen on a
 * practice subdomain, a route with no declaration — is the neutral page, because
 * there the requester has not been established as belonging anywhere.
 *
 * ## The message names no permission, and the accessor does
 *
 * The message is one sentence with nothing in it: a 403 body is read by whoever
 * triggered it, and an OTS refusal never volunteers the name of a control to
 * someone who did not already have it. The permission is on {@see $permission}
 * for an application that wants to render it, log it or decide something with
 * it; what the application does with it is the application's call.
 *
 * It names no role (`Role`: a role name never reaches a message, a log line, an
 * audit entry or a context bag), no identity and no tenant.
 *
 * Published surface (decision 0014 section 2): an application's exception
 * renderer is exactly the caller that has to catch this by name, which is the
 * same reason `AccountTypeIsSetOnce` is published. Its signature is versioned
 * from here (`AGENTS.md` section 10).
 */
final class AccessDenied extends RuntimeException
{
    private function __construct(public readonly string $permission, string $message)
    {
        parent::__construct($message);
    }

    /**
     * @param  string  $permission  The permission the route declared, which is a
     *                              name from the registry and never a value from
     *                              a request.
     */
    public static function permission(string $permission): self
    {
        return new self($permission, 'You do not have access to this page.');
    }
}
