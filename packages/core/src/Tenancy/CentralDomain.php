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
 * The domain the tenant subdomains sit under (Phase 1 deliverable 2, task T5).
 *
 * This is the **tenant domain space**, and since Phase 2 task T8 that is all it
 * is. One value answers the two questions tenant resolution asks of a host: is
 * this host below the central domain, and if it is, which single label sits
 * there. Everything else about the label — format, length, reserved names —
 * belongs to ChecksSubdomain, which this class never duplicates.
 *
 * ## It is no longer the host rule
 *
 * Until task T8 this domain was also *the* central host, and
 * {@see isCentralHost()} was what the host gate compared against. There is now a
 * list of central hosts — the sign-in host of Phase 2 deliverable 3, the patient
 * portal of Phase 9, and this domain itself — and {@see CentralHosts} owns it.
 * `ResolveTenant` asks that class, not this one. `isCentralHost()` survives as
 * what its name says and nothing more: is this host the tenant domain space
 * itself, which is the host that holds no tenant because no label sits below it.
 *
 * ## Why it is configured and not derived
 *
 * It comes from one explicit key, `ots.central_domain`, set from the
 * environment variable OTS_CENTRAL_DOMAIN. It is deliberately not parsed out of
 * `app.url`: that value exists for URL generation, carries a scheme and may
 * carry a port, and an edit to it for an unrelated reason would silently
 * redefine which hosts can hold a tenant.
 *
 * There is no default and no fallback. TenancyServiceProvider validates the
 * value at boot and refuses to boot without a usable one, because the
 * alternative to failing closed here is a platform where every host resolves to
 * no tenant and the neutral not-found page hides the misconfiguration
 * (decision 0003).
 *
 * ## The host it is given
 *
 * hostFromHeader() normalises a raw Host header: it lowercases it, because host
 * comparison is case-insensitive by DNS (RFC 4343), strips a trailing port, and
 * strips exactly one trailing dot so that the FQDN form `demo.ots.test.` is the
 * same host as `demo.ots.test`.
 *
 * It does not trim. Whitespace in a Host header is not a host that needs
 * repairing, and a padded value simply fails to match the central domain and is
 * refused. This is the same discipline as SubdomainRules: nothing is quietly
 * fixed on the way in.
 *
 * Internal (decision 0014 section 3).
 */
final class CentralDomain
{
    /**
     * The configuration key the value is read from.
     */
    public const string CONFIG_KEY = 'ots.central_domain';

    /**
     * The environment variable behind that key, named in the boot failure so an
     * operator is told what to set rather than where the code looked.
     */
    public const string ENV_KEY = 'OTS_CENTRAL_DOMAIN';

    /**
     * The longest a domain name can be.
     */
    public const int MAX_LENGTH = 253;

    /**
     * The dot and the domain, built once, because every request compares
     * against it.
     */
    private readonly string $suffix;

    private function __construct(
        /**
         * The central domain itself, for example `ots.test`.
         */
        public readonly string $domain,
    ) {
        $this->suffix = '.'.$domain;
    }

    /**
     * Accept a configured value or throw.
     *
     * @param  mixed  $value  Whatever configuration holds, including null when
     *                        the environment variable is not set.
     *
     * @throws RuntimeException when the value is not a domain tenant
     *                          subdomains can sit under.
     */
    public static function fromConfigValue(mixed $value): self
    {
        $reason = self::reasonAgainst($value);

        if ($reason !== null || ! is_string($value)) {
            // The second clause cannot be reached on its own: reasonAgainst()
            // reports a value that is not a string. It is here so the type is
            // narrowed for the constructor without a second copy of that rule.
            throw self::refuse($reason ?? 'it is not set');
        }

        return new self($value);
    }

    /**
     * Why this value is not a domain tenant subdomains can sit under, or null
     * when it is one.
     *
     * The rules live here rather than in fromConfigValue() because
     * {@see CentralHosts} checks each entry of the central host list against
     * exactly the same ones and reports the reason inside a message of its own,
     * naming which entry failed. Two copies of this list is how a host that
     * boots as a central host stops being one the day it is read as the central
     * domain.
     *
     * @param  mixed  $value  Whatever configuration holds, including null when
     *                        the environment variable is not set.
     */
    public static function reasonAgainst(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return 'it is not set';
        }

        // Whitespace and uppercase are named before the character class, for
        // the same reason SubdomainRules names them: "it holds a space" sends
        // an operator to the right place, "it holds an illegal character" does
        // not.
        if (preg_match('/\s/', $value) === 1) {
            return 'it holds whitespace';
        }

        if (preg_match('/[A-Z]/', $value) === 1) {
            return 'it is not lowercase';
        }

        // This one check removes a scheme, a port, a path, a query, userinfo
        // and an IPv6 literal in one go: each needs a character that is not
        // here.
        if (preg_match('/\A[a-z0-9.-]+\z/D', $value) !== 1) {
            return 'it holds a character other than a to z, 0 to 9, the hyphen and the dot, so it is not a bare '
                .'domain: a scheme, a port, a path or an IPv6 literal is not one';
        }

        if (strlen($value) > self::MAX_LENGTH) {
            return 'it is longer than '.self::MAX_LENGTH.' characters';
        }

        if (str_starts_with($value, '.') || str_ends_with($value, '.')) {
            return 'it starts or ends with a dot';
        }

        if (str_contains($value, '..')) {
            return 'it holds an empty label';
        }

        $labels = explode('.', $value);

        if (count($labels) < 2) {
            return 'it is a single label, and tenant subdomains sit under a domain of at least two';
        }

        foreach ($labels as $label) {
            if (strlen($label) > SubdomainRules::MAX_LENGTH) {
                return 'one of its labels is longer than '.SubdomainRules::MAX_LENGTH.' characters';
            }

            if (str_starts_with($label, '-') || str_ends_with($label, '-')) {
                return 'one of its labels starts or ends with a hyphen';
            }
        }

        if (preg_match('/\A[0-9]+\z/D', $labels[count($labels) - 1]) === 1) {
            return 'its last label is all digits, so it reads as an IP address rather than a domain';
        }

        return null;
    }

    /**
     * A raw Host header as a host this class can answer about.
     *
     * Lowercased, with a trailing port and exactly one trailing dot removed.
     * Nothing else is touched: see the class docblock on why it does not trim.
     */
    public static function hostFromHeader(string $header): string
    {
        $host = strtolower($header);

        // The port comes last in a Host header, so it goes first here. One
        // trailing dot after that, never a run of them: `demo.ots.test..` is
        // not a host anyone types by accident, and refusing it costs nothing.
        $host = (string) preg_replace('/:\d+$/', '', $host);

        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }

        return $host;
    }

    /**
     * Whether this host is the tenant domain space itself, which holds no
     * tenant because no label sits below it.
     *
     * This is not the host rule. A request is served centrally when
     * {@see CentralHosts::includes()} says so, which covers this host and every
     * other configured one (task T8).
     *
     * @param  string  $host  A host from hostFromHeader().
     */
    public function isCentralHost(string $host): bool
    {
        return $host === $this->domain;
    }

    /**
     * The one label below the central domain, or null when this host holds
     * none.
     *
     * Null covers four different hosts on purpose — the central host itself, a
     * host outside the central domain, an empty host, and a host whose label
     * would be empty — because every one of them means the same thing to the
     * caller: there is no subdomain here to look up. What the caller does about
     * it is one neutral answer, not four.
     *
     * The label is returned exactly as it appeared. A host with several labels
     * below the domain comes back as one candidate with a dot in it
     * (`a.b.ots.test` gives `a.b`), which the subdomain checker refuses as an
     * illegal character. That is deliberate: the checker is the only place that
     * decides what a legal label is, so this method never second-guesses it.
     *
     * @param  string  $host  A host from hostFromHeader().
     */
    public function labelFor(string $host): ?string
    {
        if ($host === '' || $this->isCentralHost($host)) {
            return null;
        }

        if (! str_ends_with($host, $this->suffix)) {
            return null;
        }

        $label = substr($host, 0, -strlen($this->suffix));

        return $label === '' ? null : $label;
    }

    private static function refuse(string $why): RuntimeException
    {
        return new RuntimeException(sprintf(
            'Configuration [%s], from environment variable [%s], is not a central domain: %s. Tenant '
            .'subdomains are resolved under it, so OTS refuses to boot without a usable value. Set [%s] to the '
            .'domain the tenant subdomains sit under, for example [ots.test] in local development '
            .'(decision 0003).',
            self::CONFIG_KEY,
            self::ENV_KEY,
            $why,
            self::ENV_KEY,
        ));
    }
}
