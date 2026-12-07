<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| OpenTibbStack
|--------------------------------------------------------------------------
|
| Settings that belong to the OTS framework itself rather than to Laravel or
| to a vendor package. Tenancy mechanics live in config/multitenancy.php,
| which is spatie/laravel-multitenancy's own file; this one holds what OTS
| adds around it.
|
*/

return [

    /*
     * The domain the tenant subdomains sit under.
     *
     * Every tenant is reached at <subdomain>.<central_domain>, and the domain
     * itself is the central host: it holds no tenant and serves the central
     * side of the platform (decision 0003). In local development this is
     * `ots.test`, so `demo.ots.test` is a tenant and `ots.test` is central.
     *
     * This is the host rule for the whole application. A request whose Host
     * header is neither the central host nor a host that resolves to a tenant
     * gets the neutral not-found page on every path, with one exemption for the
     * `/up` health endpoint (see OpenTibbStack\Core\Tenancy\ResolveTenant).
     *
     * There is no default on purpose. The application refuses to boot without
     * a usable value, because the alternative is a platform where no host
     * resolves to a tenant and every practice sees a not-found page that hides
     * the misconfiguration. It is also not derived from APP_URL: that value
     * exists for URL generation, carries a scheme and may carry a port, and an
     * edit to it for an unrelated reason must not be able to redefine which
     * hosts may hold a tenant.
     *
     * Validated at boot by OpenTibbStack\Core\Tenancy\CentralDomain: lowercase,
     * no whitespace, at least two labels, no scheme, port, path or IP literal.
     */
    'central_domain' => env('OTS_CENTRAL_DOMAIN'),

    /*
     * The host part of a tenant's own MySQL account.
     *
     * A MySQL account is user@host, and the host says where that account may
     * connect from. In production the tenant databases live on a database
     * server reachable only from the app server over a private network
     * (decision 0002), so the value there is that app server: an account
     * pinned to one host cannot be used from anywhere else even if its
     * password leaks.
     *
     * `%` is the default in the local and testing environments only, where
     * everything is on one machine. In any other environment this must be set
     * explicitly and a missing value refuses, in the same fail-closed shape as
     * OTS_CENTRAL_DOMAIN above. The refusal happens when a tenant is being
     * created rather than at boot, because this is an operator value and an
     * app server that never provisions a tenant must still serve requests.
     *
     * Validated by OpenTibbStack\Core\Database\TenantAccountHost.
     */
    'tenant_db_user_host' => env('OTS_TENANT_DB_USER_HOST'),

    /*
     * A suffix appended to the name of a tenant's database and MySQL account.
     *
     * For the test suite, and honoured in the testing environment only. Nothing
     * anywhere can drop a tenant database — DROP DATABASE is refused on every
     * guarded connection under every bypass purpose — so a test that creates a
     * tenant for real leaves its database behind, and every guard in the suite
     * recognises a throwaway database by the `_testing` suffix. phpunit.xml
     * sets this; it has no place in a real environment.
     *
     * In every environment but `testing` the value is ignored and a tenant's
     * database and account are named exactly `ots_t_<id>`, whatever the
     * environment variable says. See OpenTibbStack\Core\Tenancy\TenantNames.
     */
    'tenant_database_suffix' => env('OTS_TENANT_DATABASE_SUFFIX'),

    /*
     * How long the platform-wide migration lock lives, in seconds (Phase 1 task
     * T8, OpenTibbStack\Core\Console\MigrationLock).
     *
     * The lock is mandatory and there is no flag to run without it. This value
     * is only about what happens after a crash: the key expires, and the next
     * run takes it, so no operator has to delete anything by hand. Clamped to
     * 60..3600 seconds, defaulting to 900.
     *
     * It must exceed the longest single tenant migration. `ots:migrate-tenants`
     * re-checks and refreshes its ownership before each tenant, never during
     * one, so one migration that runs for longer than the whole TTL loses the
     * lock while it is still working; the run then stops at the next tenant and
     * exits non-zero. `ots:migrate-landlord` has no refresh at all, because it
     * is one unit of work rather than a loop.
     */
    'migration_lock_ttl' => env('OTS_MIGRATION_LOCK_TTL'),

];
