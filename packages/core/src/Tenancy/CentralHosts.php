<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use RuntimeException;

/**
 * The hosts that serve the central side of the platform (Phase 2 task T8).
 *
 * Until this task there was one central host, and it was the tenant domain
 * space itself. Phase 2 deliverable 3 adds a central sign-in host and Phase 9
 * adds the patient portal, and MASTERPLAN.md says it plainly: every central host
 * has to be added to the hosts the T5 host gate allows, because a host that is
 * neither central nor a tenant gets the neutral not-found page. So the one host
 * becomes a list, with one entry today.
 *
 * ## What it is and is not
 *
 * It is the host half of the gate: {@see includes()} is what `ResolveTenant`
 * asks, and a host it answers true for holds no tenant and serves central
 * routes. {@see CentralDomain} keeps the other half — which hosts may hold a
 * tenant, and which label sits below the domain — and the two never overlap,
 * which is enforced here at boot rather than hoped for.
 *
 * It is not trusted hosts. {@see trustedHostPatterns()} is built from the same
 * list because URL generation has to know the same hosts, but that middleware
 * runs after spatie's boot-time tenant determination and switches itself off
 * locally and under the test runner, so it can never be the rule. The patterns
 * live here rather than in `bootstrap/app.php` so a unit test can read them.
 *
 * ## Configuration
 *
 * `ots.central_hosts`, from `OTS_CENTRAL_HOSTS`, comma separated. Unset — which
 * is the shipped default and every environment today — means the list is the
 * tenant domain space alone, so nothing about an existing deployment changes.
 *
 * The first entry is **canonical**: {@see canonical()} is the host the passkey
 * relying-party ID is taken from (task T13) and the host every URL the system
 * generates sits on. One value, visible in configuration, rather than a fourth
 * environment variable that has to agree with the list.
 *
 * ## Entries are listed normalised, never repaired
 *
 * An entry is compared against a Host header that has been through
 * {@see CentralDomain::hostFromHeader()}, so an entry that is not already in
 * that form could never match the header it was written for. Rather than
 * normalise it here — which would be the one place in this namespace that
 * quietly fixes its input, against the discipline SubdomainRules and
 * CentralDomain both hold — an entry that `hostFromHeader()` would change is
 * refused and the operator is told to write it in the form it is compared in.
 * Whitespace is refused for the same reason and is reported as whitespace: a
 * space after a comma is the mistake an operator actually makes, so the message
 * names it.
 *
 * Because every accepted entry is already normalised, a duplicate is an exact
 * string duplicate, and `AUTH.OTS.TEST`, `auth.ots.test:8443` and
 * `auth.ots.test.` are each refused before they can become a second spelling of
 * a host already in the list.
 *
 * ## A tenant host never resolves to a central host
 *
 * Two mechanisms, either of which would do on its own.
 *
 *  - **Precedence.** `ResolveTenant` answers the central branch before it
 *    reaches the finder, so a listed host is never looked up in `tenants`.
 *  - **Construction.** A listed host that sits one label below the tenant domain
 *    space is refused at boot unless that label is in
 *    {@see ReservedSubdomains}, and a reserved label is never issued to a
 *    tenant: both the finder and `CreateTenant` go through `ChecksSubdomain`,
 *    which refuses it.
 *
 * The reserved-label rule is why this class refuses rather than reserves. The
 * tidier design — feeding the list into SubdomainRules so a central host's label
 * becomes reserved automatically — reserves the name from that moment on and
 * cannot see that a practice created last month already holds it, and boot must
 * not query the landlord database to find out. A name already in
 * ReservedSubdomains cannot have been issued, so requiring membership removes
 * the ordering hazard instead of documenting it.
 *
 * A host several labels below the domain (`a.b.ots.test`) is accepted without
 * that rule: ChecksSubdomain refuses a candidate with a dot in it, so no tenant
 * can ever hold one. A host outside the domain entirely is accepted for the same
 * kind of reason — no tenant can sit there at all.
 *
 * Nothing here reads the database, at boot or afterwards. The overlap check is
 * against ReservedSubdomains, which is code.
 *
 * ## What this does not detect
 *
 * A label added to ReservedSubdomains *after* a practice already holds it. The
 * reserved list is the thing this class trusts, so a name added to it late is
 * trusted late too: boot would accept the matching central host and the gate
 * would answer centrally on a host that still has a tenant row behind it. Boot
 * cannot see that without querying the landlord database, which it does not do.
 * The ReservedSubdomains docblock already says removing an entry needs an
 * argument in review; adding one for a name that might be in use needs the same,
 * and that review is the control.
 *
 * Internal (decision 0014 section 3).
 */
final class CentralHosts
{
    /**
     * The configuration key the list is read from.
     */
    public const string CONFIG_KEY = 'ots.central_hosts';

    /**
     * The environment variable behind that key, named in the boot failure so an
     * operator is told what to set rather than where the code looked.
     */
    public const string ENV_KEY = 'OTS_CENTRAL_HOSTS';

    /**
     * What separates one host from the next.
     */
    public const string SEPARATOR = ',';

    /**
     * The hosts as a lookup, built once because this is a singleton and
     * {@see includes()} runs on every request.
     *
     * @var array<string, true>
     */
    private readonly array $lookup;

    /**
     * @param  list<string>  $hosts  Normalised, validated, in configured order,
     *                               with the canonical host first.
     */
    private function __construct(
        private readonly array $hosts,
        private readonly CentralDomain $domain,
    ) {
        $this->lookup = array_fill_keys($hosts, true);
    }

    /**
     * Accept a configured value or throw.
     *
     * @param  mixed  $value  Whatever configuration holds, including null when
     *                        the environment variable is not set.
     * @param  CentralDomain  $domain  The tenant domain space, which is both the
     *                                 default entry and what the overlap rule is
     *                                 measured against.
     *
     * @throws RuntimeException when the value is not a usable list of central
     *                          hosts.
     */
    public static function fromConfigValue(mixed $value, CentralDomain $domain): self
    {
        if ($value === null) {
            // The shipped default: the tenant domain space is the only central
            // host, which is what every environment had before task T8.
            return new self([$domain->domain], $domain);
        }

        if (! is_string($value)) {
            throw self::refuse('it is not a string');
        }

        $entries = explode(self::SEPARATOR, $value);

        // An empty value is refused rather than read as the default, because
        // "unset" and "set to nothing" are different statements and only one of
        // them is a request for the default.
        if (array_filter($entries, static fn (string $entry): bool => $entry !== '') === []) {
            throw self::refuse(
                'it is empty. Leave ['.self::ENV_KEY.'] unset to use the central domain as the only central '
                .'host; an empty value is not the same thing',
            );
        }

        $hosts = [];

        foreach ($entries as $index => $entry) {
            self::assertEntryIsAHost($index, $entry);

            if (isset($hosts[$entry])) {
                throw self::refuseEntry(
                    $index,
                    'it repeats a host already listed. Each central host appears once',
                );
            }

            self::assertEntryCannotBeATenant($index, $entry, $domain);

            $hosts[$entry] = true;
        }

        return new self(array_keys($hosts), $domain);
    }

    /**
     * Every central host, in configured order, canonical first.
     *
     * @return list<string>
     */
    public function all(): array
    {
        return $this->hosts;
    }

    /**
     * The canonical central host: the passkey relying-party ID (task T13) and
     * the host for every URL the system generates.
     */
    public function canonical(): string
    {
        return $this->hosts[0];
    }

    /**
     * Whether this host serves the central side, and therefore holds no tenant.
     *
     * One array lookup, which is what the host gate spends per request.
     *
     * @param  string  $host  A host from CentralDomain::hostFromHeader().
     */
    public function includes(string $host): bool
    {
        return isset($this->lookup[$host]);
    }

    /**
     * The trusted-host patterns for URL generation and redirects.
     *
     * The wildcard over the tenant domain space covers every tenant host and the
     * domain itself. A central host that sits under that domain is already
     * covered by it; one outside it gets an anchored pattern of its own, because
     * otherwise a redirect issued on the sign-in host would be generated against
     * a host Symfony does not trust.
     *
     * `preg_quote` is called without a delimiter, which is what this pattern has
     * always been built with: every character that matters in a hostname is
     * escaped by the default set, and passing a delimiter would change the
     * existing pattern for no gain.
     *
     * @return list<string>
     */
    public function trustedHostPatterns(): array
    {
        $patterns = ['^(.+\.)?'.preg_quote($this->domain->domain).'$'];

        foreach ($this->hosts as $host) {
            if ($this->domain->isCentralHost($host) || $this->domain->labelFor($host) !== null) {
                // Inside the tenant domain space, so the wildcard above already
                // covers it.
                continue;
            }

            $patterns[] = '^'.preg_quote($host).'$';
        }

        return $patterns;
    }

    /**
     * One entry is a host, written in the form it is compared in.
     *
     * @throws RuntimeException
     */
    private static function assertEntryIsAHost(int $index, string $entry): void
    {
        if (CentralDomain::hostFromHeader($entry) !== $entry) {
            throw self::refuseEntry(
                $index,
                'it is not a normalised host: it carries an uppercase character, a port or a trailing dot. A '
                .'central host is compared against a normalised Host header, so it is listed in that form '
                .'rather than repaired here',
            );
        }

        $reason = CentralDomain::reasonAgainst($entry);

        if ($reason !== null) {
            // The same rules the central domain itself passes, so a host cannot
            // boot as a central host and fail as the central domain. The
            // whitespace reason is the one an operator meets most: a space after
            // a comma.
            throw self::refuseEntry($index, 'it is not a host: '.$reason);
        }
    }

    /**
     * One entry is a host no practice can hold.
     *
     * @throws RuntimeException
     */
    private static function assertEntryCannotBeATenant(int $index, string $entry, CentralDomain $domain): void
    {
        $label = $domain->labelFor($entry);

        if ($label === null || str_contains($label, '.')) {
            // The tenant domain space itself, a host outside it, or a host
            // several labels below it. None of the three can hold a tenant.
            return;
        }

        if (! in_array($label, ReservedSubdomains::all(), strict: true)) {
            throw self::refuseEntry(
                $index,
                'it sits under the tenant domain space and its label ['.$label.'] is not reserved, so a '
                .'practice could already hold it or be given it. Add the label to '
                .ReservedSubdomains::class.' before listing the host',
            );
        }
    }

    private static function refuseEntry(int $index, string $why): RuntimeException
    {
        return self::refuse('entry ['.$index.'] is wrong: '.$why);
    }

    private static function refuse(string $why): RuntimeException
    {
        return new RuntimeException(sprintf(
            'Configuration [%s], from environment variable [%s], is not a list of central hosts: %s. The host '
            .'gate serves a request only on a central host or on a host that resolves to a tenant, so OTS '
            .'refuses to boot without a usable list. Set [%s] to the central hosts separated by [%s], '
            .'canonical host first, or leave it unset to use the central domain alone '
            .'(MASTERPLAN.md Phase 2 deliverable 3).',
            self::CONFIG_KEY,
            self::ENV_KEY,
            $why,
            self::ENV_KEY,
            self::SEPARATOR,
        ));
    }
}
