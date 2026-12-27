<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use OpenTibbStack\Core\Models\Landlord\Tenant;
use RuntimeException;

/**
 * A practice's own address, built (Phase 2 deliverable 3, decision 0024, task
 * T10).
 *
 * {@see CentralDomain} can take a host apart — `isCentralHost()`, `labelFor()` —
 * and until this task nothing in OTS put one together: every URL the platform
 * generated sat on a central host, which `CentralHosts::canonical()` answers. The
 * handoff is the first thing that has to send a browser **to a practice**, so
 * this is the one place `<subdomain>.<domain>` is spelt, and the one place the
 * scheme is decided.
 *
 * ## Always https, never the request's scheme
 *
 * {@see SCHEME} is a constant and is `https://`. There is no legitimate http
 * handoff: the token crosses two hosts in a form body, and a scheme taken from
 * the request would mean a browser on a plain-http development host generating a
 * plain-http origin for a credential. This is the call decision 0021 section 3
 * already made for the passkey origin, and `CoreServiceProvider` builds that one
 * the same way — the literal `https`, with no port, because `CentralHosts`
 * refuses an entry that carries one.
 *
 * The consequence is stated rather than hidden: the handoff cannot be exercised
 * over plain http, so a developer who wants to click through it by hand needs
 * https locally. The test suite drives the legs directly and never follows a
 * generated origin, which is why the suite does not need it.
 *
 * ## The subdomain is re-checked even though it was checked at creation
 *
 * `CreateTenant` refuses a subdomain that is not legal, so a stored row holds a
 * legal one. It is re-checked here anyway, through {@see SubdomainRules}, the
 * one place that decides what a legal label is: this class concatenates a value
 * from a database row into a URL that a browser is told to go to, and a
 * re-validation that costs one call is cheaper than the argument about whether a
 * row can be trusted. The refusal names the tenant by **id** and never by name
 * (decision 0015).
 *
 * Internal (decision 0014 section 3). It is one of the classes the open item for
 * publishing the tenant-iteration surface covers.
 */
final class TenantHost
{
    /**
     * The scheme every origin this class builds carries.
     */
    public const string SCHEME = 'https://';

    private function __construct() {}

    /**
     * The host this practice is reached at, for example `demo.ots.test`.
     *
     * @throws RuntimeException when the row's subdomain is not a legal label.
     */
    public static function hostFor(Tenant $tenant, CentralDomain $domain): string
    {
        $subdomain = $tenant->subdomain;

        $refusal = (new SubdomainRules)->refusalFor($subdomain);

        if ($refusal !== null) {
            $key = $tenant->getKey();

            throw new RuntimeException(sprintf(
                'Tenant [%s] has a subdomain that is not a legal label (%s), so no address can be built for '
                .'it. The subdomain is checked when a practice is created, so a row that fails here has been '
                .'changed outside OpenTibbStack\Core\Tenancy\CreateTenant (decision 0003).',
                // The id and never the name (decision 0015). A row with no key
                // is named `unknown` rather than guessed at: a message is not
                // worth a second failure mode.
                is_int($key) || is_string($key) ? (string) $key : 'unknown',
                $refusal->name,
            ));
        }

        return $subdomain.'.'.$domain->domain;
    }

    /**
     * The origin this practice is reached at, for example
     * `https://demo.ots.test`.
     *
     * @throws RuntimeException when the row's subdomain is not a legal label.
     */
    public static function originFor(Tenant $tenant, CentralDomain $domain): string
    {
        return self::originForHost(self::hostFor($tenant, $domain));
    }

    /**
     * The origin for a host that has already been resolved and checked.
     *
     * For the central side, where the host comes from {@see CentralHosts} rather
     * than from a tenant row. It is here and not on that class so that one
     * constant decides the scheme for both sides of the handoff.
     *
     * @param  string  $host  A normalised host. Nothing is validated here: the
     *                        caller has either read it from configuration or
     *                        matched it against configuration, and a class that
     *                        re-checked an already-checked value would be a
     *                        second opinion about what a central host is.
     */
    public static function originForHost(string $host): string
    {
        return self::SCHEME.$host;
    }
}
