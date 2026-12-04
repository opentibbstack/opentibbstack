<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use OpenTibbStack\Core\Contracts\ChecksSubdomain;
use OpenTibbStack\Core\Enums\SubdomainRefusal;
use OpenTibbStack\Core\Exceptions\SubdomainRefused;

/**
 * The one gate a tenant subdomain passes through (Phase 1 deliverable 3, task
 * T4).
 *
 * The subdomain finder (task T5) and the tenant creation command (task T6) both
 * come through the ChecksSubdomain contract, so resolution and creation can
 * never disagree about what a legal subdomain is. This class is the only place
 * the rules live: there is no second copy in a form request, a console command
 * or a database constraint.
 *
 * ## The rules, in the order they are checked
 *
 * Order matters only for the message. The first failure wins, and the order is
 * chosen so the reason names the most specific cause: a padded `" WWW "` is
 * reported as whitespace rather than as a reserved name, because telling an
 * operator their name is reserved when the real problem is a stray space sends
 * them looking for a different name.
 *
 *  1. not empty                             SubdomainRefusal::Empty
 *  2. no whitespace, anywhere                           ::Whitespace
 *  3. no uppercase character                            ::NotLowercase
 *  4. only a-z, 0-9 and the hyphen                      ::IllegalCharacter
 *  5. at most 63 characters                             ::TooLong
 *  6. no hyphen at either end                           ::HyphenAtEdge
 *  7. does not start with `xn--`                        ::PunycodeLabel
 *  8. no two hyphens in a row                           ::ConsecutiveHyphens
 *  9. not in ReservedSubdomains::all()                  ::Reserved
 *
 * Checks run on bytes, not characters: no /u modifier and strlen() rather than
 * mb_strlen(). After rule 4 the string is ASCII by construction, so the 63 in
 * rule 5 is the same 63 as the DNS label limit and the same 63 as the
 * `tenants.subdomain` column, with no encoding in between to disagree about.
 *
 * ## Two rules that go beyond DNS
 *
 * **Consecutive hyphens are refused anywhere.** RFC 1035 permits them. No
 * practice name needs `demo--clinic`, and refusing the pair removes the whole
 * reserved-LDH class in one rule, including prefixes that are not `xn--` yet:
 * RFC 5890 reserves every label whose third and fourth characters are hyphens.
 *
 * **`xn--` has its own refusal** even though rule 8 would catch it, because
 * "internationalised names are not accepted, pick an ASCII name" is a different
 * conversation with an operator than "two hyphens in a row". It is checked
 * first for that reason only. Refusing it is what stops a tenant registering a
 * punycode homograph of another practice's name under the shared wildcard
 * certificate.
 *
 * There is deliberately no all-numeric rule. `12345` is a legal DNS label and a
 * legal practice name, and it cannot be mistaken for an IPv4 address: a label
 * is one component, and a dot is already an illegal character.
 *
 * ## What this class does not do
 *
 * It never alters its input. See the ChecksSubdomain docblock for where
 * normalisation happens instead, and why it is the caller's job.
 *
 * It does not look at the `tenants` table. Uniqueness is the unique index's
 * job, and asking "is this free?" here would hand the caller an answer that is
 * already stale (task T6 writes inside a transaction and lets the index refuse).
 *
 * Internal (decision 0014 section 3): the contract is the public surface.
 */
final class SubdomainRules implements ChecksSubdomain
{
    /**
     * The longest a DNS label can be, which is also the length of the
     * `tenants.subdomain` column in the T3 migration.
     */
    public const int MAX_LENGTH = 63;

    /**
     * The reserved names as a lookup, built once because this is a singleton.
     *
     * @var array<string, true>
     */
    private readonly array $reserved;

    public function __construct()
    {
        $this->reserved = array_fill_keys(ReservedSubdomains::all(), true);
    }

    public function refusalFor(string $subdomain): ?SubdomainRefusal
    {
        if ($subdomain === '') {
            return SubdomainRefusal::Empty;
        }

        // \s before the character-class check, so padding and an embedded
        // newline are named as what they are rather than as an illegal
        // character. A null byte is not \s and falls through to rule 4.
        if (preg_match('/\s/', $subdomain) === 1) {
            return SubdomainRefusal::Whitespace;
        }

        if (preg_match('/[A-Z]/', $subdomain) === 1) {
            return SubdomainRefusal::NotLowercase;
        }

        if (preg_match('/\A[a-z0-9-]+\z/D', $subdomain) !== 1) {
            return SubdomainRefusal::IllegalCharacter;
        }

        if (strlen($subdomain) > self::MAX_LENGTH) {
            return SubdomainRefusal::TooLong;
        }

        if (str_starts_with($subdomain, '-') || str_ends_with($subdomain, '-')) {
            return SubdomainRefusal::HyphenAtEdge;
        }

        if (str_starts_with($subdomain, 'xn--')) {
            return SubdomainRefusal::PunycodeLabel;
        }

        if (str_contains($subdomain, '--')) {
            return SubdomainRefusal::ConsecutiveHyphens;
        }

        if (isset($this->reserved[$subdomain])) {
            return SubdomainRefusal::Reserved;
        }

        return null;
    }

    public function assert(string $subdomain): void
    {
        $refusal = $this->refusalFor($subdomain);

        if ($refusal !== null) {
            throw SubdomainRefused::because($refusal, $subdomain);
        }
    }
}
