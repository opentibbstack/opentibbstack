<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Contracts\ChecksSubdomain;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use RuntimeException;
use Spatie\Multitenancy\Contracts\IsTenant;

/**
 * The tenancy layer of the framework core.
 *
 * OTS runs on spatie/laravel-multitenancy v4 (decision 0003). The package
 * supplies the mechanics of making one tenant current; everything specific to
 * OTS — resolving a tenant from its subdomain, switching the connection, the
 * cache, the session, the queue and the file storage path, and the per-tenant
 * MySQL credentials — lives in this namespace and registers here.
 *
 * After Phase 1 task T5 this provider registers the subdomain resolution side
 * of tenancy and nothing else: the subdomain checker (deliverable 3), the
 * central domain the subdomains sit under, the finder that reads a tenant from
 * the Host header, the two middlewares that gate a request on it, and the
 * neutral not-found response they return. There is still no switch-tenant task
 * (task T5b), so a tenant is made current without the database connection, the
 * cache, the session, the queue or the file storage path following it. Each of
 * those lands with the task that can also prove isolation for it (AGENTS.md
 * rules 7 to 9).
 *
 * What it does on boot is fail when the wiring is not what decision 0003
 * requires: the landlord and tenant connections have to be named explicitly and
 * be different, the tenant connection has to be a template with no database and
 * no credentials of its own, and the central domain has to be configured and
 * usable. Those three per-tenant values belong to the tenant row, and the
 * switch-tenant task is the only code that sets them.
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
     * A constant for the same reason as LandlordMigrations::CONNECTION: no
     * caller gets to choose a connection name, which is the connection half of
     * AGENTS.md rule 5.
     */
    public const string CONNECTION = 'tenant';

    /**
     * Values on the tenant connection that must be empty in configuration,
     * because they are per-tenant and come from the tenant row.
     *
     * @var list<string>
     */
    private const PER_TENANT_KEYS = ['database', 'username', 'password'];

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
     */
    public function register(): void
    {
        $this->app->singleton(ChecksSubdomain::class, static fn (): ChecksSubdomain => new SubdomainRules);

        $this->app->singleton(
            CentralDomain::class,
            static fn (Application $app): CentralDomain => CentralDomain::fromConfigValue(
                $app->make(Repository::class)->get(CentralDomain::CONFIG_KEY),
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
    }

    public function boot(Repository $config): void
    {
        $this->assertConnectionsAreNamed($config);
        $this->assertTenantConnectionIsATemplate($config);
        $this->assertTenantModelIsTheOtsModel($config);
        $this->assertCentralDomainIsConfigured($config);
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
     * that must never be quiet. Fail closed at boot instead.
     */
    private function assertTenantConnectionIsATemplate(Repository $config): void
    {
        foreach (self::PER_TENANT_KEYS as $key) {
            $value = $config->get('database.connections.'.self::CONNECTION.'.'.$key);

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
