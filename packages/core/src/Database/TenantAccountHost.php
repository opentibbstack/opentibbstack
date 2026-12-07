<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Database;

use RuntimeException;

/**
 * The host part of a tenant's MySQL account (Phase 1 deliverable 4, task T6).
 *
 * A MySQL account is `user@host`, and the host is where that account may connect
 * from. In production the tenant databases live on a database server reachable
 * only from the app server over a private network (decision 0002), so the right
 * value there is the app server, not `%`: an account pinned to one host cannot
 * be used from anywhere else even if its password leaks.
 *
 * ## Fail closed outside local and testing
 *
 * `%` is the default in `local` and `testing` only, where everything is on one
 * machine. In every other environment the value must be set explicitly and a
 * missing one is a refusal naming the variable, in the same shape as
 * `OTS_CENTRAL_DOMAIN` — the alternative is a platform that silently grants
 * every tenant account the right to connect from anywhere.
 *
 * The check runs when a tenant is being created rather than at boot, for the
 * reason given on `ProvisioningConnection`: this is an operator value, and an
 * app server that never provisions a tenant must not refuse to serve requests
 * because it is unset.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class TenantAccountHost
{
    public const string CONFIG_KEY = 'ots.tenant_db_user_host';

    public const string ENV_KEY = 'OTS_TENANT_DB_USER_HOST';

    /**
     * The value used when nothing is configured, and the only environments in
     * which that is allowed.
     */
    public const string LOCAL_DEFAULT = '%';

    /**
     * @var list<string>
     */
    private const array DEFAULTED_ENVIRONMENTS = ['local', 'testing'];

    /**
     * What a host may hold.
     *
     * Letters, digits, dots, hyphens, underscores, the two MySQL wildcards and
     * the colon and slash an IPv6 address with a netmask needs. No quote
     * character and no backslash, because this value is written into a
     * statement as a quoted literal rather than bound.
     */
    private const string PATTERN = '/\A[A-Za-z0-9._%:\/-]{1,255}\z/D';

    private function __construct(public string $value) {}

    /**
     * @param  mixed  $value  Whatever configuration holds, including null when
     *                        the environment variable is not set.
     *
     * @throws RuntimeException when the value is unusable, or absent outside
     *                          local and testing.
     */
    public static function fromConfigValue(mixed $value, string $environment): self
    {
        if ($value === null || $value === '') {
            if (in_array($environment, self::DEFAULTED_ENVIRONMENTS, true)) {
                return new self(self::LOCAL_DEFAULT);
            }

            throw self::refuse(
                'it is not set',
                'In the ['.$environment.'] environment it has no default: the tenant databases are reached '
                .'only from the app server (decision 0002), so the account is pinned to that host rather than '
                .'left open to connect from anywhere',
            );
        }

        if (! is_string($value) || preg_match(self::PATTERN, $value) !== 1) {
            throw self::refuse(
                'it is not a host MySQL would accept in an account name',
                'Use a host, an IP address or a MySQL host pattern: letters, digits, dots, hyphens, '
                .'underscores and the % and _ wildcards',
            );
        }

        if (! in_array($environment, self::DEFAULTED_ENVIRONMENTS, true) && $value === self::LOCAL_DEFAULT) {
            throw self::refuse(
                'it is [%], which lets a tenant account connect from anywhere',
                'That is the local and testing default only. Set it to the app server that reaches the '
                .'database server (decision 0002)',
            );
        }

        return new self($value);
    }

    private static function refuse(string $why, string $what): RuntimeException
    {
        return new RuntimeException(sprintf(
            'Configuration [%s], from environment variable [%s], cannot be used as the host of a tenant MySQL '
            .'account: %s. %s.',
            self::CONFIG_KEY,
            self::ENV_KEY,
            $why,
            $what,
        ));
    }
}
