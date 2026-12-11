<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use OpenTibbStack\Core\Exceptions\TenantDatabaseUnusable;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use RuntimeException;

/**
 * The one piece of code that points the tenant database connection at a
 * tenant, and the one piece that puts it back (Phase 1 deliverable 5, task
 * T5b).
 *
 * `config/database.php` ships the `tenant` connection as a template: it names
 * no database and carries no username and no password, because each tenant has
 * its own database and its own MySQL user that can reach only that database
 * (decision 0003). This class fills those three values from the current
 * tenant's own row and takes them back out again, so no other code ever names a
 * tenant database or a tenant credential (AGENTS.md rule 5).
 *
 * `SwitchTenantDatabase` is the spatie task that calls it. The split is
 * deliberate: the task is the vendor contract, this is the behaviour, and the
 * behaviour is testable without making a tenant current.
 *
 * ## The template is captured once, before anything can change it
 *
 * The pristine template is snapshotted in `TenancyServiceProvider::register()`,
 * and `snapshotFrom()` is what refuses a template that already carries a
 * per-tenant value. Register runs before any service provider boots, so the
 * snapshot is taken before spatie can determine a tenant and before this class
 * can have written anything.
 *
 * That ordering matters. spatie makes the tenant current while the service
 * providers boot, so by the time a provider's `boot()` runs, the live
 * configuration may already hold a tenant's database name and credentials. A
 * boot-time check that re-read live configuration would therefore report a
 * correctly switched connection as a misconfigured one, and whether it did so
 * would depend on the order two unrelated packages happen to boot in. Reading
 * the snapshot instead makes the check mean the same thing in either order.
 *
 * `reset()` restores the snapshot verbatim rather than blanking three keys, so
 * no drift in the rest of the connection array can survive a tenant.
 *
 * ## Lazy, not eager: purge and let the next use connect
 *
 * `pointAt()` and `reset()` purge the connection, which disconnects it and
 * drops the `Connection` object from the manager. They do not reconnect. The
 * next use of the connection re-resolves it from configuration, which is also
 * what re-attaches the OTS statement policy to it, because resolving a
 * connection dispatches `ConnectionEstablished` (task T-A1).
 *
 * Two consequences, both accepted:
 *
 *  - A request that never touches tenant data never opens a tenant connection.
 *  - **An unreachable tenant database surfaces as a `QueryException` at first
 *    use, not as a `TenantDatabaseUnusable` at the moment the tenant is made
 *    current.** A wrong host, a database that does not exist yet, a MySQL user
 *    that was never created or a password MySQL rejects are all driver
 *    failures, and they are reported where the driver reports them. What this
 *    class refuses up front is a tenant *row* that cannot produce a connection
 *    at all.
 *
 * ## Two constraints this puts on the tenant creation command (task T6)
 *
 * Both are consequences of code that is already here, recorded where T6 will
 * look rather than left to be rediscovered:
 *
 *  - **T6 cannot run `CREATE DATABASE` over the tenant connection.** The
 *    connection refuses to resolve while it is blank, and it is blank until a
 *    tenant is current, which cannot happen before that tenant's database
 *    exists. Provisioning runs on the landlord connection or on a connection of
 *    its own.
 *  - **T6 cannot run `DROP DATABASE` on any guarded connection.** The statement
 *    policy refuses it everywhere, under every bypass purpose but the test
 *    harness's throwaway-database teardown, because no per-table rule can see
 *    which tables a dropped database destroys (task T-A1, task T9b). So the
 *    rollback path for a half-created tenant cannot simply drop what it made,
 *    and needs its own design.
 *
 * Nothing in OTS holds on to a `Connection` instance, and nothing should:
 * Eloquent resolves its connection by name for every query, so a purge is
 * enough. A `Connection` object kept across a switch would keep its own
 * reconnector, built from the configuration it was made with, and reconnect to
 * the previous tenant's database.
 *
 * Internal (decision 0014 section 3).
 */
final class TenantConnection
{
    /**
     * The tenant connection name, as configured in `config/database.php`.
     *
     * A constant for the same reason as `LandlordMigrations::CONNECTION`: no
     * caller gets to choose a connection name, which is the connection half of
     * AGENTS.md rule 5.
     */
    public const string NAME = 'tenant';

    /**
     * The values on the tenant connection that are per-tenant, and therefore
     * must be empty in configuration and come from the tenant row.
     *
     * @var list<string>
     */
    public const array PER_TENANT_KEYS = ['database', 'username', 'password'];

    /**
     * The tenant-row column each of those keys is filled from.
     *
     * @var array<string, string>
     */
    private const array COLUMN_FOR_KEY = [
        'database' => 'database',
        'username' => 'db_username',
        'password' => 'db_password',
    ];

    /**
     * The shapes a tenant's database name and MySQL user have to have.
     *
     * This is a safety check, not a naming convention. The database name and
     * the username are not bound parameters: they travel into the PDO DSN and
     * into the connector's own statements, where a separator or a quote
     * character is syntax rather than data. Restricting both to word characters
     * means neither can be read as anything but an identifier, whatever wrote
     * the row.
     *
     * The lengths are the real limits: MySQL allows 64 characters for a
     * database identifier and 32 for an account name.
     *
     * The naming convention itself belongs to the tenant creation command (task
     * T6), which is what decides what a tenant's database and user are called.
     * T6 may tighten these patterns. It may never loosen them.
     *
     * Anchored with `\A`, `\z` and the `D` modifier, as every pattern in OTS
     * that validates an identifier is: `$` on its own also matches immediately
     * before a trailing newline, so `/^\w+$/` accepts `"ots_t_1\n"` (task
     * T12b).
     */
    private const string DATABASE_PATTERN = '/\A[A-Za-z0-9_]{1,64}\z/D';

    private const string USERNAME_PATTERN = '/\A[A-Za-z0-9_]{1,32}\z/D';

    /**
     * @param  array<string, mixed>  $template  The pristine connection template.
     * @param  Closure(): DatabaseManager  $databaseManager  Resolved on use rather than
     *                                                       held, so that capturing the
     *                                                       snapshot while providers are
     *                                                       still registering does not
     *                                                       force the database manager to
     *                                                       be built that early.
     * @param  Closure(): ConnectionFactory  $connectionFactory
     */
    private function __construct(
        private readonly Repository $config,
        private readonly array $template,
        private readonly Closure $databaseManager,
        private readonly Closure $connectionFactory,
    ) {}

    /**
     * Capture the pristine tenant connection template, refusing one that is not
     * a template.
     *
     * A configured database name, username or password would be a shared
     * fallback: a tenant query made with no current tenant would then connect
     * to something instead of failing, which is the one failure mode that must
     * never be quiet. Fail closed here, while the application is still
     * registering.
     *
     * @param  Closure(): DatabaseManager  $databaseManager
     * @param  Closure(): ConnectionFactory  $connectionFactory
     */
    public static function snapshotFrom(
        Repository $config,
        Closure $databaseManager,
        Closure $connectionFactory,
    ): self {
        $template = $config->get('database.connections.'.self::NAME);

        if (! is_array($template)) {
            throw new RuntimeException(sprintf(
                'Connection [%s] is not configured in config/database.php. The tenant side is never reached '
                .'through the default connection (decision 0003).',
                self::NAME,
            ));
        }

        foreach (self::PER_TENANT_KEYS as $key) {
            $value = $template[$key] ?? null;

            if ($value !== '' && $value !== null) {
                throw new RuntimeException(sprintf(
                    'The [%s] connection must not configure [%s]. The database name, the username and the '
                    .'password are per-tenant: they come from the tenant row through the switch-tenant task, '
                    .'never from configuration or the environment (decision 0003).',
                    self::NAME,
                    $key,
                ));
            }
        }

        /** @var array<string, mixed> $template */
        return new self($config, $template, $databaseManager, $connectionFactory);
    }

    /**
     * The pristine template, as captured.
     *
     * @return array<string, mixed>
     */
    public function template(): array
    {
        return $this->template;
    }

    /**
     * Point the connection at one tenant's database, as that tenant's own MySQL
     * user.
     *
     * Every value is read and checked before anything is written, so a refusal
     * leaves the configuration exactly as it was. A half-filled connection —
     * tenant A's database with tenant B's credentials, or a database name with
     * no user — is worse than no connection at all, and it is the kind of state
     * a check-as-you-go version produces when the third value turns out to be
     * missing.
     *
     * The whole connection array is replaced from the snapshot rather than
     * three keys being set on top of whatever is there, so the previous
     * tenant's values cannot survive in a key this method does not write.
     *
     * @throws TenantDatabaseUnusable
     */
    public function pointAt(Tenant $tenant): void
    {
        $id = self::identify($tenant);

        $values = [];

        foreach (self::PER_TENANT_KEYS as $key) {
            $column = self::COLUMN_FOR_KEY[$key];

            // getAttribute() rather than the property, so that the value is
            // checked as what the row actually holds. It applies the casts, so
            // the password arrives decrypted through TenantDatabasePassword,
            // which is the only code allowed to read that column.
            $value = $tenant->getAttribute($column);

            if (! is_string($value) || $value === '') {
                throw TenantDatabaseUnusable::missingValue($column, $id);
            }

            $values[$key] = $value;
        }

        self::assertIdentifier($values['database'], self::COLUMN_FOR_KEY['database'], $id, self::DATABASE_PATTERN);
        self::assertIdentifier($values['username'], self::COLUMN_FOR_KEY['username'], $id, self::USERNAME_PATTERN);

        $this->write(array_replace($this->template, $values));
    }

    /**
     * Put the connection back to the fail-closed template.
     *
     * Called when a tenant is forgotten: at the end of a queued job, between
     * tenants in a `tenants:artisan` run, at the end of an Octane request, and
     * by the unwinding spatie does when a later switch-tenant task throws. From
     * here on the connection refuses to resolve at all, which is the point.
     */
    public function reset(): void
    {
        $this->write($this->template);
    }

    /**
     * Refuse to build the tenant connection while it is still the template.
     *
     * Registered as a connection resolver on the tenant connection name, so it
     * runs inside `DatabaseManager::makeConnection()`: before a DSN is built
     * and before the driver is asked for anything. Without it, reaching the
     * connection with no current tenant would be a driver error about a missing
     * database, which reads like an outage rather than like the application
     * having lost track of which practice it is serving.
     *
     * Safe to call more than once, and safe to call at any point in the boot
     * sequence. The resolver reads the configuration it is handed at the moment
     * a connection is resolved, so registering it after a tenant has already
     * been made current changes nothing for that tenant and still refuses the
     * next blank resolution.
     */
    public function refuseWhileBlank(): void
    {
        $connectionFactory = $this->connectionFactory;

        ($this->databaseManager)()->extend(
            self::NAME,
            /**
             * @param  array<string, mixed>  $config
             */
            static function (array $config, string $name) use ($connectionFactory): Connection {
                foreach (self::PER_TENANT_KEYS as $key) {
                    $value = $config[$key] ?? null;

                    if (! is_string($value) || $value === '') {
                        throw TenantDatabaseUnusable::noCurrentTenant($key);
                    }
                }

                return $connectionFactory()->make($config, $name);
            },
        );
    }

    /**
     * Write a connection array and drop any open connection built from the
     * previous one.
     *
     * The purge is what makes the switch real. Setting configuration alone
     * leaves the manager holding a `Connection` whose PDO handle is still
     * attached to the previous tenant's database, and the next query would run
     * there.
     *
     * @param  array<string, mixed>  $connection
     */
    private function write(array $connection): void
    {
        $this->config->set('database.connections.'.self::NAME, $connection);

        ($this->databaseManager)()->purge(self::NAME);
    }

    /**
     * @throws TenantDatabaseUnusable
     */
    private static function assertIdentifier(string $value, string $column, string|int $id, string $pattern): void
    {
        if (preg_match($pattern, $value) !== 1) {
            throw TenantDatabaseUnusable::malformedIdentifier($column, $id, $pattern);
        }
    }

    /**
     * How a tenant is named in an exception message: by key, never by name
     * (decision 0015).
     */
    private static function identify(Tenant $tenant): string|int
    {
        $key = $tenant->getKey();

        return is_int($key) || is_string($key) ? $key : 'unsaved';
    }
}
