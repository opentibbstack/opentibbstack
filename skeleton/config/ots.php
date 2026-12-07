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

];
