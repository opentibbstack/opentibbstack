<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Database;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use OpenTibbStack\Core\Console\LandlordMigrations;
use RuntimeException;

/**
 * The connection tenant provisioning runs on (Phase 1 deliverable 4, task T6).
 *
 * Creating a tenant means `CREATE DATABASE`, `CREATE USER` and `GRANT`, and
 * none of them can run on the `tenant` connection: that connection refuses to
 * resolve while it is blank, and it is blank until a tenant is current, which
 * cannot happen before that tenant's database exists (see `TenantConnection`).
 * So provisioning needs a connection of its own.
 *
 * It is not the landlord connection, and that is the point of this class. The
 * account provisioning runs as holds `CREATE USER`, which on MySQL can alter any
 * non-`SUPER` account on the server, and `GRANT OPTION`, which can hand
 * privileges out. That is an operator credential. The credential the application
 * serves web requests with must not be it.
 *
 * ## Fail closed outside local and testing
 *
 * `DB_PROVISION_*` falls back to the landlord `DB_*` values **only** when the
 * application environment is `local` or `testing`, so a developer machine and
 * CI need nothing configured. In every other environment a missing
 * `DB_PROVISION_USERNAME`, host or database is a refusal that names the
 * variables to set. There is no silent fallback to the request-serving
 * credential: a platform that provisioned tenants with its web user would be
 * running every request with the privileges above and nobody would be told.
 *
 * ## Resolved on use, not at boot
 *
 * The check runs when a tenant is actually being created, not while the
 * application boots. An app server that never provisions a tenant — the normal
 * case, because provisioning is an operator command — must not refuse to serve
 * requests because an operator variable is unset. The refusal still happens
 * before any statement reaches MySQL, which is what matters.
 *
 * Internal (decision 0014 section 3).
 */
final class ProvisioningConnection
{
    /**
     * The connection name, as configured in config/database.php.
     *
     * A constant for the same reason as `LandlordMigrations::CONNECTION` and
     * `TenantConnection::NAME`: no caller gets to choose a connection name,
     * which is the connection half of AGENTS.md rule 5.
     */
    public const string NAME = 'provisioning';

    /**
     * The environments in which the landlord values are an acceptable fallback.
     *
     * @var list<string>
     */
    private const array FALLBACK_ENVIRONMENTS = ['local', 'testing'];

    /**
     * The environment variables behind the connection, named in the refusal so
     * an operator is told what to set.
     *
     * @var list<string>
     */
    public const array ENV_KEYS = [
        'DB_PROVISION_HOST',
        'DB_PROVISION_PORT',
        'DB_PROVISION_DATABASE',
        'DB_PROVISION_USERNAME',
        'DB_PROVISION_PASSWORD',
    ];

    /**
     * The keys that must carry a value before provisioning may run.
     *
     * The password is not among them. An empty password is wrong, but it is
     * MySQL that gets to say so: a developer MySQL account with no password is
     * a real setup, and refusing it here would be this class inventing a
     * requirement.
     *
     * @var list<string>
     */
    private const array REQUIRED_KEYS = ['host', 'database', 'username'];

    /**
     * @param  Closure(): DatabaseManager  $databaseManager  Resolved on use rather
     *                                                       than held, so binding
     *                                                       this class does not
     *                                                       force the database
     *                                                       manager to be built.
     */
    public function __construct(
        private readonly Repository $config,
        private readonly Closure $databaseManager,
        private readonly string $environment,
    ) {}

    /**
     * Make the provisioning connection usable and hand back its name.
     *
     * Writes the resolved connection array back to configuration and purges any
     * connection built from the previous one, the same way `TenantConnection`
     * does, so the next use re-resolves it — which is also what attaches the
     * statement policy to it (task T-A1).
     *
     * @throws RuntimeException when the connection is not configured, or is not
     *                          configured enough to run outside local and
     *                          testing.
     */
    public function prepare(): string
    {
        $connection = $this->config->get('database.connections.'.self::NAME);

        if (! is_array($connection)) {
            throw new RuntimeException(sprintf(
                'Connection [%s] is not configured in config/database.php. Tenant provisioning runs on its own '
                .'connection: the tenant connection is blank until a tenant exists, and the landlord '
                .'connection is the credential that serves requests (decision 0002).',
                self::NAME,
            ));
        }

        /** @var array<string, mixed> $connection */
        $resolved = $this->fill($connection);

        $this->config->set('database.connections.'.self::NAME, $resolved);

        ($this->databaseManager)()->purge(self::NAME);

        return self::NAME;
    }

    /**
     * Fill whatever the environment did not supply, or refuse.
     *
     * @param  array<string, mixed>  $connection
     * @return array<string, mixed>
     */
    private function fill(array $connection): array
    {
        $missing = array_values(array_filter(
            self::REQUIRED_KEYS,
            static function (string $key) use ($connection): bool {
                $value = $connection[$key] ?? null;

                return (! is_string($value) && ! is_int($value)) || $value === '';
            },
        ));

        if ($missing === []) {
            return $connection;
        }

        if (! in_array($this->environment, self::FALLBACK_ENVIRONMENTS, true)) {
            throw new RuntimeException(sprintf(
                'Tenant provisioning is not configured: the [%s] connection is missing [%s]. Set %s. The '
                .'landlord values are used as a fallback only in the local and testing environments, never '
                .'here: the provisioning account holds CREATE USER and GRANT OPTION, so it is an operator '
                .'credential and must not be the one serving requests (decision 0002).',
                self::NAME,
                implode(', ', $missing),
                implode(', ', self::ENV_KEYS),
            ));
        }

        $landlord = $this->config->get('database.connections.'.LandlordMigrations::CONNECTION);

        if (! is_array($landlord)) {
            throw new RuntimeException(sprintf(
                'Connection [%s] is not configured in config/database.php, so the [%s] connection has nothing '
                .'to fall back to.',
                LandlordMigrations::CONNECTION,
                self::NAME,
            ));
        }

        // Only the keys that were missing are taken, so an explicitly
        // configured provisioning host or account is never overwritten by the
        // landlord one.
        foreach ($missing as $key) {
            $connection[$key] = $landlord[$key] ?? null;
        }

        foreach (['port', 'password', 'unix_socket', 'charset', 'collation', 'options'] as $key) {
            if (($connection[$key] ?? null) === null || ($connection[$key] ?? null) === '') {
                $connection[$key] = $landlord[$key] ?? $connection[$key] ?? null;
            }
        }

        return $connection;
    }
}
