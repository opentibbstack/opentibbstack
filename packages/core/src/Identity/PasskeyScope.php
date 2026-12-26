<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use OpenTibbStack\Core\Tenancy\CentralDomain;
use OpenTibbStack\Core\Tenancy\CentralHosts;
use RuntimeException;

/**
 * Whether this installation may serve passkeys at all, decided at boot (Phase 2
 * deliverable 5, decision 0021 section 3, task T13).
 *
 * The shape `OpenTibbStack\Core\Tenancy\SessionCookieScope` set: a static
 * assertion called from `CoreServiceProvider::boot()`, throwing with one sentence
 * that names the configuration key, the environment variable and what to change.
 * A boot failure rather than a runtime one, because every answer below is a fact
 * about the deployment and not about a request: an operator should learn it the
 * first time the application starts, not the first time somebody reaches for a
 * security key.
 *
 * ## Four refusals
 *
 *  - **The value is not a boolean.** Laravel's `env()` casts only `true`,
 *    `false`, `(true)`, `(false)`, `empty` and `null`, so `OTS_PASSKEYS=1`
 *    arrives as the string `"1"` and is truthy by accident. A feature switched on
 *    by a typo is not a feature anybody chose.
 *  - **Enabled, and the canonical central host is the tenant domain space.** A
 *    relying-party ID is matched by domain suffix, so a credential registered for
 *    `ots.test` can be presented on every practice subdomain under it, and the
 *    central second factor would be reusable on a practice hostname. Practices
 *    live on their own subdomains precisely so one practice's hostname cannot
 *    speak for another.
 *  - **Enabled, and the canonical central host is an IP literal.** A
 *    relying-party ID must be a valid domain string. An IPv4 or IPv6 literal is
 *    not one, and the browser refuses the ceremony with an error the server never
 *    sees. This one is **unreachable today** and is kept deliberately:
 *    {@see CentralHosts} already refuses every spelling of an IP literal as an
 *    entry — its last label is all digits, so it reads as an address rather than
 *    a domain — so a list cannot contain one. It is the second lock on the same
 *    door, in the shape `RouteDeclarations` and its middleware already use, for a
 *    list built some other way. `PasskeyScopeTest` asserts the refusal where it
 *    really happens.
 *  - **Enabled, and there is no canonical host at all.** Unreachable through
 *    `CentralHosts`, which refuses an empty list at boot; kept because this class
 *    must not be the thing that builds an origin out of nothing if that ever
 *    changes.
 *
 * ## What it deliberately does not check
 *
 * A **port**. `CentralHosts` already refuses an entry carrying one, as
 * not-normalised, so a canonical host can never have a port and there is nothing
 * here to re-check. The consequence is a stated limit rather than a surprise: an
 * installation serving HTTPS on a port other than 443 cannot use passkeys,
 * because the browser's origin would carry the port and would not match the
 * configured one.
 *
 * A **secure context**. Whether the browser reached this over HTTPS is a fact
 * about one request and cannot be known at boot. The page says so when
 * `navigator.credentials` is unavailable.
 *
 * Internal (decision 0014 section 3).
 */
final class PasskeyScope
{
    /**
     * The configuration key this rule is about.
     */
    public const string CONFIG_KEY = 'ots.passkeys';

    /**
     * The environment variable behind it, named in every failure so an operator
     * is told what to change rather than where the code looked.
     */
    public const string ENV_KEY = 'OTS_PASSKEYS';

    /**
     * Accept a configured value or throw.
     *
     * @param  mixed  $value  Whatever configuration holds, including null when
     *                        the environment variable is not set — which is the
     *                        shipped default and means off.
     *
     * @throws RuntimeException when passkeys could not be served safely.
     */
    public static function assertUsable(mixed $value, CentralHosts $hosts, CentralDomain $domain): void
    {
        if ($value === null) {
            // Unset is the shipped default and means off. Unlike SESSION_DOMAIN,
            // where unset is the only safe value, here unset and `false` are the
            // same statement and both are accepted.
            return;
        }

        if (! is_bool($value)) {
            throw new RuntimeException(sprintf(
                'Configuration [%s], from environment variable [%s], is not a boolean: it holds a %s. Laravel '
                .'casts only true, false, (true), (false), empty and null, so a value such as 1, yes or on '
                .'arrives as a string and is true by accident. Write [%s=true] or [%s=false], or leave it '
                .'unset (decision 0021).',
                self::CONFIG_KEY,
                self::ENV_KEY,
                get_debug_type($value),
                self::ENV_KEY,
                self::ENV_KEY,
            ));
        }

        if ($value === false) {
            return;
        }

        $canonical = $hosts->canonical();

        if ($canonical === '') {
            throw new RuntimeException(sprintf(
                'Configuration [%s], from environment variable [%s], is on, but there is no canonical central '
                .'host to take a passkey relying-party ID from. Set [OTS_CENTRAL_HOSTS] (decision 0021).',
                self::CONFIG_KEY,
                self::ENV_KEY,
            ));
        }

        if (self::isAnIpLiteral($canonical)) {
            throw new RuntimeException(sprintf(
                'Configuration [%s], from environment variable [%s], is on, but the canonical central host [%s] '
                .'is an IP address. A passkey relying-party ID must be a domain name, and a browser refuses the '
                .'ceremony with an error the server never sees. Put a domain name first in [OTS_CENTRAL_HOSTS], '
                .'or leave [%s] off (decision 0021).',
                self::CONFIG_KEY,
                self::ENV_KEY,
                $canonical,
                self::ENV_KEY,
            ));
        }

        if ($canonical === $domain->domain) {
            throw new RuntimeException(sprintf(
                'Configuration [%s], from environment variable [%s], is on, but the canonical central host [%s] '
                .'is the tenant domain space itself. A passkey relying-party ID is matched by domain suffix, so '
                .'a credential registered for [%s] can be presented on every practice subdomain under it, and '
                .'the central second factor would be reusable on a practice hostname. Put a dedicated central '
                .'host first in [OTS_CENTRAL_HOSTS] — a reserved label such as auth — or leave [%s] off '
                .'(decision 0021).',
                self::CONFIG_KEY,
                self::ENV_KEY,
                $canonical,
                $canonical,
                self::ENV_KEY,
            ));
        }
    }

    /**
     * Whether this host is an IP address rather than a domain name.
     *
     * Brackets are stripped first, because an IPv6 host is written `[::1]` in a
     * URL and `::1` is what `FILTER_VALIDATE_IP` recognises. Both spellings must
     * be caught: either would be accepted by `CentralHosts`, which validates the
     * shape of a Host header and not what kind of name it is.
     */
    private static function isAnIpLiteral(string $host): bool
    {
        $bare = trim($host, '[]');

        return filter_var($host, FILTER_VALIDATE_IP) !== false
            || filter_var($bare, FILTER_VALIDATE_IP) !== false;
    }
}
