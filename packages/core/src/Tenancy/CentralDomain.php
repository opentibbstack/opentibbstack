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
 * One value answers the only three questions tenant resolution asks of a host:
 * is this the central host itself, is it a host below the central domain, and
 * if it is, which single label sits there. Everything else about the label —
 * format, length, reserved names — belongs to ChecksSubdomain, which this class
 * never duplicates.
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
        if (! is_string($value) || $value === '') {
            throw self::refuse('it is not set');
        }

        // Whitespace and uppercase are named before the character class, for
        // the same reason SubdomainRules names them: "it holds a space" sends
        // an operator to the right place, "it holds an illegal character" does
        // not.
        if (preg_match('/\s/', $value) === 1) {
            throw self::refuse('it holds whitespace');
        }

        if (preg_match('/[A-Z]/', $value) === 1) {
            throw self::refuse('it is not lowercase');
        }

        // This one check removes a scheme, a port, a path, a query, userinfo
        // and an IPv6 literal in one go: each needs a character that is not
        // here.
        if (preg_match('/\A[a-z0-9.-]+\z/D', $value) !== 1) {
            throw self::refuse(
                'it holds a character other than a to z, 0 to 9, the hyphen and the dot, so it is not a bare '
                .'domain: a scheme, a port, a path or an IPv6 literal is not one',
            );
        }

        if (strlen($value) > self::MAX_LENGTH) {
            throw self::refuse('it is longer than '.self::MAX_LENGTH.' characters');
        }

        if (str_starts_with($value, '.') || str_ends_with($value, '.')) {
            throw self::refuse('it starts or ends with a dot');
        }

        if (str_contains($value, '..')) {
            throw self::refuse('it holds an empty label');
        }

        $labels = explode('.', $value);

        if (count($labels) < 2) {
            throw self::refuse('it is a single label, and tenant subdomains sit under a domain of at least two');
        }

        foreach ($labels as $label) {
            if (strlen($label) > SubdomainRules::MAX_LENGTH) {
                throw self::refuse('one of its labels is longer than '.SubdomainRules::MAX_LENGTH.' characters');
            }

            if (str_starts_with($label, '-') || str_ends_with($label, '-')) {
                throw self::refuse('one of its labels starts or ends with a hyphen');
            }
        }

        if (preg_match('/\A[0-9]+\z/D', $labels[count($labels) - 1]) === 1) {
            throw self::refuse('its last label is all digits, so it reads as an IP address rather than a domain');
        }

        return new self($value);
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
     * Whether this host is the central host itself, which holds no tenant.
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
