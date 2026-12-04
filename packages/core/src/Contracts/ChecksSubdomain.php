<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Contracts;

use OpenTibbStack\Core\Enums\SubdomainRefusal;
use OpenTibbStack\Core\Exceptions\SubdomainRefused;

/**
 * Decides whether a string may be used as a tenant's subdomain (Phase 1
 * deliverable 3, task T4).
 *
 * Resolve this from the container. The implementation is
 * OpenTibbStack\Core\Tenancy\SubdomainRules, which is internal: the format
 * rules and the reserved list are the framework's business, and a caller that
 * could pass them in could pass in a shorter list.
 *
 * One checker serves both ends of Phase 1, so the two can never disagree:
 *
 *  - the subdomain finder (task T5) calls refusalFor() on the label it read
 *    from the host, before it looks a tenant up, so a reserved or malformed
 *    label never reaches a query;
 *  - the tenant creation command (task T6) calls assert(), so a refusal stops
 *    the creation rather than being reported and ignored.
 *
 * Two methods rather than one because those two needs differ. A request for
 * `www.` from an ordinary crawler is not an exceptional event and must not cost
 * a thrown exception and a stack trace in the log on every hit; a creation
 * command given a reserved name must stop dead.
 *
 * ## This never alters its input
 *
 * An implementation is a predicate. It does not trim, lowercase, strip or
 * otherwise repair the candidate, and it never reports a refusal for a value
 * other than the one it was given. Uppercase and whitespace are refusals with
 * their own reason (SubdomainRefusal::NotLowercase, ::Whitespace), not silent
 * fixes, because the stored subdomain is what appears in every URL and in the
 * unique index on the `tenants` table: a checker that quietly accepted
 * `" WWW "` would leave its caller unable to say what was stored.
 *
 * Normalisation therefore belongs to the caller, in exactly two places:
 *
 *  - task T6 lowercases and trims the operator's input, shows the normalised
 *    value back, and then calls assert() on it;
 *  - task T5 lowercases the host before splitting the label off, because host
 *    comparison is case-insensitive by DNS (RFC 4343), and then calls
 *    refusalFor() once. One candidate, one answer: no trimming, no stripping
 *    and no retry with a variant.
 *
 * Published surface (decision 0014 section 2): an application may implement
 * this interface, and changing its signature needs a proposal.
 */
interface ChecksSubdomain
{
    /**
     * Why this candidate may not be used, or null if it may.
     *
     * @param  string  $subdomain  Untrusted input. It may be empty, arbitrarily
     *                             long and arbitrary bytes.
     */
    public function refusalFor(string $subdomain): ?SubdomainRefusal;

    /**
     * Accept this candidate or throw.
     *
     * @param  string  $subdomain  Untrusted input, as above.
     *
     * @throws SubdomainRefused when refusalFor() would return a refusal. The
     *                          exception carries that same refusal.
     */
    public function assert(string $subdomain): void;
}
