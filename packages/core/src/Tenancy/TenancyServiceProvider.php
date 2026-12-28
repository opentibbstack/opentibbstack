<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Queue\QueueManager;
use Illuminate\Session\SessionManager;
use Illuminate\Support\ServiceProvider;
use OpenTibbStack\Core\Access\RoleGrants;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\ChecksSubdomain;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\ProvisioningConnection;
use OpenTibbStack\Core\Database\StatementGuard;
use OpenTibbStack\Core\Database\StatementPolicy;
use OpenTibbStack\Core\Database\TenantAccountHost;
use OpenTibbStack\Core\Database\TenantDatabaseProvisioner;
use OpenTibbStack\Core\Database\TenantObjectInventory;
use OpenTibbStack\Core\Database\TestTenantDatabaseTeardown;
use OpenTibbStack\Core\Encryption\AddressPseudonym;
use OpenTibbStack\Core\Identity\LoginLimits;
use OpenTibbStack\Core\Identity\SessionConfigRules;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Queue\OtsRedisConnector;
use OpenTibbStack\Core\Queue\OtsRedisQueue;
use RuntimeException;
use Spatie\Multitenancy\Contracts\IsTenant;
use Spatie\Multitenancy\Events\ForgotCurrentTenantEvent;
use Spatie\Multitenancy\Events\MadeTenantCurrentEvent;

/**
 * The tenancy layer of the framework core.
 *
 * OTS runs on spatie/laravel-multitenancy v4 (decision 0003). The package
 * supplies the mechanics of making one tenant current; everything specific to
 * OTS — resolving a tenant from its subdomain, switching the connection, the
 * cache, the session, the queue and the file storage path, and the per-tenant
 * MySQL credentials — lives in this namespace and registers here.
 *
 * After Phase 1 task T5b this provider registers the subdomain resolution side
 * of tenancy — the subdomain checker (deliverable 3), the central domain the
 * subdomains sit under, the finder that reads a tenant from the Host header,
 * the two middlewares that gate a request on it, and the neutral not-found
 * response they return — and, after task T8, three of the switch-tenant tasks:
 * the one that points the tenant database connection at the current tenant's own
 * database and MySQL user, and the two that move the cache and the session to
 * that tenant's key space in Redis. The session has a task of its own rather
 * than riding the cache, because its handler holds a copy of the cache store
 * rather than the store itself (see SwitchTenantSession). The queue and the file
 * storage path still do not follow a tenant: the queue lands in task T9 and
 * storage in Phase 7, each with the task that can also prove isolation for it
 * (AGENTS.md rules 7 to 9).
 *
 * Task T8 also added the Redis boot guard: see RedisRequirements for what it
 * refuses and why it has no exemption for console processes.
 *
 * What it does on registration is capture the pristine tenant connection
 * template, and fail when that template is not one: a configured database name,
 * username or password would be a shared fallback. This happens in register()
 * rather than in boot() because spatie makes the tenant current while the
 * service providers boot, so by boot time the live configuration may already
 * hold a tenant's own values. See TenantConnection.
 *
 * What it does on boot is fail when the rest of the wiring is not what decision
 * 0003 requires: the landlord and tenant connections have to be named
 * explicitly and be different, the captured template has to carry none of the
 * three per-tenant values, the central domain has to be configured and usable,
 * and the central hosts have to be a usable list none of which a practice could
 * also hold (Phase 2 task T8). Those three values belong to the tenant row, and
 * the switch-tenant task is the only code that sets them.
 *
 * This namespace is the one exemption from the ots.landlordTenantMix rule
 * (decision 0014 section 5): resolving and switching tenants means holding a
 * landlord tenant record and a tenant model in the same class. The exemption
 * is a namespace prefix, so it covers classes added under
 * OpenTibbStack\Core\Tenancy\ later, and nothing outside it.
 */
final class TenancyServiceProvider extends ServiceProvider
{
    /**
     * The tenant connection name, as configured in config/database.php.
     *
     * One definition, on TenantConnection, which is the class that owns that
     * connection. No caller gets to choose a connection name, which is the
     * connection half of AGENTS.md rule 5.
     */
    public const string CONNECTION = TenantConnection::NAME;

    /**
     * Bind the subdomain checker (task T4) and the resolution services (task
     * T5).
     *
     * The checker is a singleton because the reserved lookup is built in its
     * constructor and the finder resolves it on every request. It is bound by
     * the contract only: the rules class is internal, so nothing outside core
     * may name it (decision 0014 section 3), and an application that has to
     * extend the rules does so by rebinding the contract.
     *
     * The tenant model reaches the finder and the route middleware as a
     * factory, not an instance. Spatie binds IsTenant from
     * `multitenancy.tenant_model` while the application boots, which is after
     * this method runs, so resolving it here would be an ordering bet; a
     * closure makes it a request-time lookup instead.
     *
     * TenantConnection is the one thing here that is built now rather than
     * bound lazily (task T5b). It snapshots the pristine tenant connection
     * template, and the snapshot is only pristine if it is taken before
     * anything can switch a tenant in. Registration is the last moment that is
     * guaranteed: every provider registers before any provider boots, and
     * spatie determines the current tenant while providers boot. The database
     * manager and the connection factory are still reached through closures, so
     * capturing the snapshot this early does not force either to be built.
     */
    public function register(): void
    {
        $app = $this->app;

        $this->app->instance(TenantConnection::class, TenantConnection::snapshotFrom(
            $this->app->make(Repository::class),
            static fn (): DatabaseManager => $app->make(DatabaseManager::class),
            static fn (): ConnectionFactory => $app->make(ConnectionFactory::class),
        ));

        $this->app->singleton(
            SwitchTenantDatabase::class,
            static fn (Application $app): SwitchTenantDatabase => new SwitchTenantDatabase(
                $app->make(TenantConnection::class),
            ),
        );

        // The cache and session switch (task T8). The cache manager is reached
        // lazily through the container rather than resolved here: building it
        // while providers are registering would force the cache configuration to
        // be read before the application has finished assembling it, and this
        // task is only ever used once a tenant becomes current.
        $this->app->singleton(
            SwitchTenantCache::class,
            static fn (Application $app): SwitchTenantCache => new SwitchTenantCache(
                $app->make(CacheManager::class),
                $app->make(Repository::class),
            ),
        );

        // The session switch (task T8). The session manager arrives through the
        // container for the same reason the cache manager does, and the task
        // resolves the session driver itself when it runs: the handler holds its
        // own copy of the cache store, so the cache task's prefix never reaches
        // it. See SwitchTenantSession.
        $this->app->singleton(
            SwitchTenantSession::class,
            static fn (Application $app): SwitchTenantSession => new SwitchTenantSession(
                $app->make(SessionManager::class),
            ),
        );

        // The read-only write gate (task T10). A singleton because it holds two
        // pieces of per-process state — whether the schema maintenance window is
        // open, and whether this unit of work has already written its audit
        // entry — and a second instance would hold neither. The audit log and the
        // migrator's table name are reached lazily: the gate is built the first
        // time a statement reaches a tenant connection, and that is also the
        // first time either is needed.
        $this->app->singleton(
            TenantWriteGate::class,
            static fn (Application $app): TenantWriteGate => new TenantWriteGate(
                $app->make(WritesAudit::class),
                static function () use ($app): string {
                    $table = $app->make(Repository::class)->get('database.migrations.table');

                    // Laravel accepts either a table name or an array under
                    // `database.migrations`, and a repository that has not been
                    // configured returns null. The migrator's own default is
                    // `migrations`, so a value that is not a usable name falls
                    // back to the same one the migrator would have used.
                    return is_string($table) && $table !== '' ? $table : 'migrations';
                },
            ),
        );

        $this->app->singleton(ChecksSubdomain::class, static fn (): ChecksSubdomain => new SubdomainRules);

        $this->app->singleton(
            CentralDomain::class,
            static fn (Application $app): CentralDomain => CentralDomain::fromConfigValue(
                $app->make(Repository::class)->get(CentralDomain::CONFIG_KEY),
            ),
        );

        // The hosts that serve the central side (Phase 2 task T8). It takes the
        // central domain rather than reading the configuration key itself,
        // because the tenant domain space is both the default entry and what the
        // overlap rule is measured against, and the two must be the same object
        // the finder resolves under.
        $this->app->singleton(
            CentralHosts::class,
            static fn (Application $app): CentralHosts => CentralHosts::fromConfigValue(
                $app->make(Repository::class)->get(CentralHosts::CONFIG_KEY),
                $app->make(CentralDomain::class),
            ),
        );

        $this->app->singleton(NeutralNotFound::class, static fn (): NeutralNotFound => new NeutralNotFound);

        $this->app->singleton(
            SubdomainTenantFinder::class,
            static fn (Application $app): SubdomainTenantFinder => new SubdomainTenantFinder(
                $app->make(CentralDomain::class),
                $app->make(ChecksSubdomain::class),
                static fn (): IsTenant => $app->make(IsTenant::class),
            ),
        );

        $this->app->singleton(
            RequireTenant::class,
            static fn (Application $app): RequireTenant => new RequireTenant(
                static fn (): IsTenant => $app->make(IsTenant::class),
                $app->make(NeutralNotFound::class),
            ),
        );

        $this->registerTenantCreation();
    }

    /**
     * Bind tenant creation (Phase 1 deliverable 4, task T6).
     *
     * Everything here is lazy, and that is the point rather than a detail. The
     * provisioning connection and the tenant account host both fail closed on
     * missing configuration, and both are operator values: an app server that
     * never creates a tenant must not refuse to serve requests because one of
     * them is unset. Binding them as singletons means the refusal happens when
     * a tenant is actually being created, which is still before any statement
     * reaches MySQL. See ProvisioningConnection and TenantAccountHost.
     *
     * The tenant model arrives as a factory for the same reason as above:
     * spatie binds IsTenant while the application boots, which is after this
     * runs, and an application may subclass the published model.
     */
    private function registerTenantCreation(): void
    {
        $app = $this->app;

        $this->app->singleton(
            TenantNames::class,
            static fn (Application $app): TenantNames => TenantNames::forEnvironment(
                $app->environment(),
                $app->make(Repository::class)->get(TenantNames::SUFFIX_CONFIG_KEY),
            ),
        );

        $this->app->singleton(
            ProvisioningConnection::class,
            static fn (Application $app): ProvisioningConnection => new ProvisioningConnection(
                $app->make(Repository::class),
                static fn (): DatabaseManager => $app->make(DatabaseManager::class),
                $app->environment(),
            ),
        );

        $this->app->singleton(
            TenantAccountHost::class,
            static fn (Application $app): TenantAccountHost => TenantAccountHost::fromConfigValue(
                $app->make(Repository::class)->get(TenantAccountHost::CONFIG_KEY),
                $app->environment(),
            ),
        );

        // The read-only counterpart of the provisioner (task T6a). Lazy for the
        // same reason: it reaches MySQL on the provisioning connection, which
        // fails closed on missing configuration, and most processes never
        // resolve it at all.
        $this->app->singleton(
            TenantObjectInventory::class,
            static fn (Application $app): TenantObjectInventory => new TenantObjectInventory(
                static fn (): DatabaseManager => $app->make(DatabaseManager::class),
                $app->make(ProvisioningConnection::class),
            ),
        );

        $this->app->singleton(
            TenantDatabaseProvisioner::class,
            static fn (Application $app): TenantDatabaseProvisioner => new TenantDatabaseProvisioner(
                static fn (): DatabaseManager => $app->make(DatabaseManager::class),
                $app->make(ProvisioningConnection::class),
                $app->make(TenantAccountHost::class),
                $app->environment(),
            ),
        );

        // The teardown counterpart of the provisioner, for the test harness
        // only (task T9b). It refuses outside the testing environment and
        // refuses any name but a throwaway tenant database's, so binding it
        // everywhere costs nothing: in production it is a class that can only
        // throw.
        $this->app->singleton(
            TestTenantDatabaseTeardown::class,
            static fn (Application $app): TestTenantDatabaseTeardown => new TestTenantDatabaseTeardown(
                static fn (): DatabaseManager => $app->make(DatabaseManager::class),
                $app->make(ProvisioningConnection::class),
                $app->make(StatementPolicy::class),
                $app->environment(),
            ),
        );

        $this->app->singleton(
            TenantMigrations::class,
            static fn (Application $app): TenantMigrations => new TenantMigrations(
                $app->make(Migrator::class),
                $app,
                $app->make(TenantWriteGate::class),
            ),
        );

        // Step 7 of tenant creation (task T5). Bound as a singleton beside the
        // migration runner it follows: both do one job inside one tenant's own
        // database, and both open a maintenance window to do it.
        $this->app->singleton(
            SeedTenantDefaults::class,
            static fn (Application $app): SeedTenantDefaults => new SeedTenantDefaults(
                $app->make(WritesAudit::class),
                $app->make(RoleGrants::class),
                $app->make(TenantWriteGate::class),
                $app->make(DatabaseManager::class),
            ),
        );

        $this->app->singleton(
            CreateTenant::class,
            static fn (Application $app): CreateTenant => new CreateTenant(
                $app->make(ChecksSubdomain::class),
                $app->make(WritesAudit::class),
                $app->make(TenantDatabaseProvisioner::class),
                $app->make(TenantMigrations::class),
                $app->make(TenantNames::class),
                $app->make(DatabaseManager::class),
                $app->make(SeedTenantDefaults::class),
                // Spatie binds IsTenant to the class name in
                // multitenancy.tenant_model, so this is a fresh, unsaved
                // instance of the configured model, and boot() has already
                // refused a model that is not this one or a subclass of it.
                static fn (): Tenant => $app->make(IsTenant::class),
            ),
        );

        // The state-change action (task T11). Bound explicitly rather than left
        // to auto-wiring for the same reason everything else here is: the
        // dependencies of the code that moves a practice between lifecycle
        // states are worth reading in one place.
        $this->app->singleton(
            ChangeTenantState::class,
            static fn (Application $app): ChangeTenantState => new ChangeTenantState(
                $app->make(WritesAudit::class),
                $app->make(TenantMigrations::class),
                $app->make(DatabaseManager::class),
            ),
        );
    }

    public function boot(Repository $config): void
    {
        $this->assertConnectionsAreNamed($config);
        $this->assertTenantConnectionIsATemplate();
        $this->assertTenantModelIsTheOtsModel($config);
        $this->assertCentralDomainIsConfigured($config);
        $this->assertCentralHostsAreConfigured($config);
        $this->assertRedisIsConfigured($config);
        $this->assertSessionCookieIsHostOnly($config);
        $this->assertSessionCookieIsSecure($config);
        $this->assertSessionDeadlinesAreCoherent($config);
        $this->assertLoginProtectionIsUsable($config);

        // Registered here rather than in register() because it needs the
        // database manager, and nothing should force that to be built while
        // providers are still registering. Registering it at boot is not an
        // ordering bet: the resolver reads the configuration it is handed when a
        // connection is resolved, so it refuses the next blank resolution
        // whether or not a tenant is already current by now. See
        // TenantConnection::refuseWhileBlank().
        $this->app->make(TenantConnection::class)->refuseWhileBlank();

        $this->registerQueueDriver();
        $this->registerWriteGate();
    }

    /**
     * Put the read-only write gate in front of every statement (task T10).
     *
     * It is registered as a second inspector on the guard the core provider
     * already attached to every connection, rather than attaching a second
     * callback of its own: one attachment, one WeakMap, one visible order. The
     * guard reads its inspector list when a statement runs, so registering here
     * — after the core provider has already swept the connections resolved
     * during boot — still covers those connections.
     *
     * The two listeners are the audit bound. A unit of work begins when a tenant
     * is made current and ends when one is forgotten, so those are the two
     * moments the gate may write its next `tenant.write_refused` entry. Spatie
     * fires both events from `IsTenant::makeCurrent()` and `forgetCurrent()`,
     * which every path goes through: a request, a queued job and one tenant's
     * turn in a per-tenant command.
     */
    private function registerWriteGate(): void
    {
        $app = $this->app;

        $this->app->make(StatementGuard::class)->inspectWith($this->app->make(TenantWriteGate::class));

        $events = $this->app->make(Dispatcher::class);

        foreach ([MadeTenantCurrentEvent::class, ForgotCurrentTenantEvent::class] as $event) {
            $events->listen($event, static function () use ($app): void {
                $app->make(TenantWriteGate::class)->forgetRecordedRefusal();
            });
        }
    }

    /**
     * The `ots-redis` queue driver (task T9).
     *
     * `config/queue.php` names this driver rather than `redis`, so every queue
     * name the application composes goes through
     * `OpenTibbStack\Core\Queue\OtsRedisQueue` and carries its tenant
     * (`AGENTS.md` rule 8). Registering a driver rather than replacing the
     * `redis` one leaves Laravel's own connector in place and makes the swap
     * visible in configuration, where `skeleton/tests/Feature/TenancyConfigTest.php`
     * pins it.
     *
     * At boot rather than in register(), because the connector needs the Redis
     * factory, and because `QueueManager` resolves a connector only when a
     * connection is first used — so this is in place long before anything
     * queues.
     */
    private function registerQueueDriver(): void
    {
        $this->app->make(QueueManager::class)->addConnector(
            OtsRedisQueue::DRIVER,
            fn (): OtsRedisConnector => new OtsRedisConnector($this->app->make(RedisFactory::class)),
        );
    }

    /**
     * The central domain the tenant subdomains sit under is configured and
     * usable.
     *
     * Fail closed, for the same reason the tenant connection template does.
     * Without this value every host resolves to no tenant, so every practice
     * sees the neutral not-found page and the platform looks empty rather than
     * misconfigured. The validation lives on CentralDomain, which is also what
     * the finder uses, so configuration and resolution cannot disagree about
     * what the domain is.
     */
    private function assertCentralDomainIsConfigured(Repository $config): void
    {
        CentralDomain::fromConfigValue($config->get(CentralDomain::CONFIG_KEY));
    }

    /**
     * The central hosts are a usable list, and none of them can also be a
     * tenant (Phase 2 task T8).
     *
     * Fail closed in the same shape as the central domain above, and for a
     * sharper reason: a central host that a practice could also hold is a host
     * where the gate's two branches disagree about who a request belongs to.
     * The refusal happens at boot because the list is operator configuration and
     * nothing about it can be checked per request without asking which of the
     * two answers was meant.
     *
     * The validation lives on CentralHosts, which is also what the host gate
     * uses, so configuration and resolution cannot disagree about which hosts
     * are central. It reads the central domain, never the database: the overlap
     * rule is measured against ReservedSubdomains, which is code.
     */
    /**
     * The session cookie reaches one host and not a domain (task T9).
     *
     * See {@see SessionCookieScope} for why this is a boot refusal and why it
     * lives in this task rather than in the session-security one.
     */
    private function assertSessionCookieIsHostOnly(Repository $config): void
    {
        SessionCookieScope::assertHostOnly($config->get(SessionCookieScope::CONFIG_KEY));
    }

    /**
     * The session cookie travels over HTTPS and stays same-site (task T17).
     *
     * The other half of the rule above, and the one {@see SessionCookieScope}'s
     * docblock hands to deliverable 13 by name. Relaxed in `local` and `testing`,
     * where there is no TLS to mark a cookie for; see {@see SecureCookieScope}.
     */
    private function assertSessionCookieIsSecure(Repository $config): void
    {
        SecureCookieScope::assertSecure(
            $this->app->environment(),
            $config->get(SecureCookieScope::SECURE_CONFIG_KEY),
            $config->get(SecureCookieScope::SAME_SITE_CONFIG_KEY),
        );
    }

    /**
     * The two session deadlines are inside their limits and do not contradict
     * the session store (task T17, decision 0026 section 7).
     *
     * Fail closed in the same shape as the rules above. It is a boot refusal
     * rather than a per-request check because these are operator settings, and a
     * platform that discovered mid-request that it could not decide when a
     * session ends has no safe answer to give.
     */
    private function assertSessionDeadlinesAreCoherent(Repository $config): void
    {
        SessionConfigRules::assertCoherent($config);
    }

    /**
     * Login protection can count an attempt and can key an address (task T18,
     * decision 0027).
     *
     * Two refusals, in the same fail-closed shape as the rules above, and in this
     * provider for the reason {@see SessionConfigRules} is here: every boot-time
     * check on a setting an operator writes lives in one `boot()`, whichever
     * namespace the class that owns the setting sits in.
     *
     * The free-attempt settings are refused and not clamped, in every
     * environment, because a value outside their limits is a typo and reading it
     * as something else would be a platform whose security setting is whatever the
     * code felt like.
     *
     * The derivation key is relaxed in `local` and `testing` — the two
     * environments {@see RedisRequirements::RELAXED_ENVIRONMENTS} already names —
     * so a developer who has not set one still gets a working platform everywhere
     * but the sign-in screen, which answers 503 and names the setting in the log.
     * Outside those two it refuses, because a platform that cannot key an unknown
     * address has no login protection for an unknown address.
     */
    private function assertLoginProtectionIsUsable(Repository $config): void
    {
        (new LoginLimits($config))->assertUsable();

        AddressPseudonym::assertConfigured(
            $this->app->environment(),
            $config,
            RedisRequirements::RELAXED_ENVIRONMENTS,
        );
    }

    private function assertCentralHostsAreConfigured(Repository $config): void
    {
        CentralHosts::fromConfigValue(
            $config->get(CentralHosts::CONFIG_KEY),
            CentralDomain::fromConfigValue($config->get(CentralDomain::CONFIG_KEY)),
        );
    }

    /**
     * The cache, the session and the migration lock sit where they have to
     * (task T8).
     *
     * Fail closed in the same shape as the central domain above, and with the
     * same exemptions: the two relaxed environments and nothing else, no
     * exemption for console processes. RedisRequirements carries the reasoning
     * for each check.
     */
    private function assertRedisIsConfigured(Repository $config): void
    {
        RedisRequirements::assert($this->app->environment(), $config);
    }

    /**
     * Both sides are addressed by name, never by whatever the default
     * connection happens to be.
     *
     * Spatie reads null on either key as "use the default connection". The
     * default here is the landlord connection, so a null tenant connection
     * name would run tenant queries against the central database without an
     * error anywhere.
     */
    private function assertConnectionsAreNamed(Repository $config): void
    {
        $landlord = $config->get('multitenancy.landlord_database_connection_name');
        $tenant = $config->get('multitenancy.tenant_database_connection_name');

        if ($landlord !== LandlordMigrations::CONNECTION) {
            throw new RuntimeException(sprintf(
                'multitenancy.landlord_database_connection_name must be [%s]. The central database is never '
                .'reached through the default connection (decision 0003).',
                LandlordMigrations::CONNECTION,
            ));
        }

        if ($tenant !== self::CONNECTION) {
            throw new RuntimeException(sprintf(
                'multitenancy.tenant_database_connection_name must be [%s]. Null means the default connection, '
                .'which is the landlord database, so tenant queries would run centrally (decision 0003).',
                self::CONNECTION,
            ));
        }

        foreach ([$landlord, $tenant] as $connection) {
            if ($config->get('database.connections.'.$connection) === null) {
                throw new RuntimeException(
                    "Connection [{$connection}] is not configured in config/database.php.",
                );
            }
        }
    }

    /**
     * The tenant connection carries no database name and no credentials.
     *
     * Each tenant has its own database and its own MySQL user that can reach
     * only that database (decision 0003). A configured value here would be a
     * shared fallback: a tenant query made with no current tenant would then
     * connect to something instead of failing, which is the one failure mode
     * that must never be quiet.
     *
     * Read from the snapshot TenantConnection captured in register(), never
     * from live configuration. By the time this provider boots, spatie may
     * already have made a tenant current, which fills exactly these three keys
     * with that tenant's own values — so a check against live configuration
     * would report a correctly switched connection as a misconfigured one, and
     * whether it did would depend on the order two unrelated packages happen to
     * boot in. The refusal itself has already happened, inside snapshotFrom();
     * this is what makes it visible at boot as well.
     */
    private function assertTenantConnectionIsATemplate(): void
    {
        $template = $this->app->make(TenantConnection::class)->template();

        foreach (TenantConnection::PER_TENANT_KEYS as $key) {
            $value = $template[$key] ?? null;

            if ($value !== '' && $value !== null) {
                throw new RuntimeException(sprintf(
                    'The [%s] connection must not configure [%s]. The database name, the username and the '
                    .'password are per-tenant: they come from the tenant row through the switch-tenant task, '
                    .'never from configuration or the environment (decision 0003).',
                    self::CONNECTION,
                    $key,
                ));
            }
        }
    }

    /**
     * The configured tenant model is the OTS landlord model, or a subclass of
     * it.
     *
     * Everything that makes a tenant usable sits on that model: the landlord
     * connection, the `state` cast and the `db_password` cast. Pointed at
     * spatie's own model instead, the package would still resolve a tenant row
     * and still report a database name, while handing the switch-tenant task
     * the encrypted password as if it were the password and a plain string
     * where a TenantState is expected. Nothing would fail at the point the
     * configuration was wrong.
     *
     * A subclass is accepted because published models are extendable public API
     * (decision 0014 section 1).
     */
    private function assertTenantModelIsTheOtsModel(Repository $config): void
    {
        $model = $config->get('multitenancy.tenant_model');

        if (! is_string($model) || ! is_a($model, Tenant::class, allow_string: true)) {
            throw new RuntimeException(sprintf(
                'multitenancy.tenant_model must be [%s] or a subclass of it. The casts and the landlord '
                .'connection live on that model, so any other model reads the encrypted database password as '
                .'the password itself (decision 0003).',
                Tenant::class,
            ));
        }
    }
}
