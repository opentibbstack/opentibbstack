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
     * The domain the tenant subdomains sit under: the tenant domain space.
     *
     * Every tenant is reached at <subdomain>.<central_domain> (decision 0003).
     * In local development this is `ots.test`, so `demo.ots.test` is a tenant.
     *
     * Which hosts are served centrally is `central_hosts` below, not this value.
     * Until Phase 2 task T8 this domain was also the one central host; it is
     * still a central host, because it is the first entry of that list by
     * default, but the host rule now reads the list.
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
     * The hosts that serve the central side of the platform, comma separated.
     *
     * This is the host rule for the whole application. A request whose Host
     * header is neither one of these hosts nor a host that resolves to a tenant
     * gets the neutral not-found page on every path, with one exemption for the
     * `/up` health endpoint (see OpenTibbStack\Core\Tenancy\ResolveTenant).
     *
     * Unset means the tenant domain space alone, which is what every
     * environment had before Phase 2 task T8. The central sign-in host (Phase 2
     * deliverable 3) and the patient portal (Phase 9) are added here, because a
     * host that is neither central nor a tenant gets the neutral page.
     *
     * The first entry is canonical: it is the host the passkey relying-party ID
     * is taken from and the host every generated URL sits on.
     *
     * Each entry is written exactly as a normalised Host header — lowercase, no
     * port, no trailing dot — and is refused rather than repaired if it is not.
     * Whitespace is refused too, so `ots.test, auth.ots.test` is a boot failure
     * that names the space.
     *
     * A host one label below the tenant domain space must have a reserved label
     * (OpenTibbStack\Core\Tenancy\ReservedSubdomains), so that no practice can
     * already hold it or be given it later. `auth`, `login`, `my`, `portal`,
     * `api`, `admin` and `app` are reserved already.
     *
     * Validated at boot by OpenTibbStack\Core\Tenancy\CentralHosts.
     */
    'central_hosts' => env('OTS_CENTRAL_HOSTS'),

    /*
     * Whether passkeys may be used as a second factor (Phase 2 deliverable 5,
     * decision 0021).
     *
     * Off by default, and that default is the important half. WebAuthn only
     * works in a secure context — https, or localhost — so a development host
     * served over plain http would otherwise show a button that cannot work, and
     * an off-by-default feature cannot break an existing deployment on upgrade.
     *
     * The value must be a strict boolean. Laravel's env() casts only true,
     * false, (true), (false), empty and null, so OTS_PASSKEYS=1 would arrive as
     * the string "1" and be true by accident; that is refused at boot rather
     * than honoured, because a feature switched on by a typo is not a feature
     * anybody chose.
     *
     * Turning it on has two requirements, both refused at boot if unmet:
     *
     *  - the canonical central host — the first entry of `central_hosts` above —
     *    must not be the tenant domain space, because a passkey relying-party ID
     *    is matched by domain suffix and a credential registered for the domain
     *    space would be presentable on every practice subdomain under it;
     *  - it must be a domain name and not an IP address, because a relying-party
     *    ID must be a domain string.
     *
     * It must also be served over https on port 443: the origin is built as
     * `https://` plus the canonical host, with no port, and `central_hosts`
     * refuses an entry that carries one.
     *
     * Validated at boot by OpenTibbStack\Core\Identity\PasskeyScope.
     */
    'passkeys' => env('OTS_PASSKEYS', false),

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

    /*
     * How long a handoff token lives, in seconds (Phase 2 deliverable 3,
     * decision 0024 section 2, OpenTibbStack\Core\Identity\HandoffLifetime).
     *
     * The token that carries a central sign-in to a practice subdomain is
     * single use and short lived, and this is "short". Unset means 60 seconds,
     * which is what every environment has today. Clamped to 15..300.
     *
     * The same value expires the browser handle the token is bound to: a handle
     * that outlived its token would be a secret lying around for no reason, and
     * one that died first would make a live token unspendable.
     *
     * 15 at the bottom, because the handoff is four requests across two hosts
     * and a slow connection spends seconds on them. 300 at the top, because
     * beyond that the window stops being short and the audit entry stops meaning
     * that the person was at the keyboard a moment ago.
     *
     * A number outside the range is clamped rather than refused, as
     * OTS_MIGRATION_LOCK_TTL is. A value that is not a whole number of seconds
     * is refused, because that is a typo rather than a preference and reading it
     * as zero would expire every token before it was issued.
     */
    'handoff_token_ttl' => env('OTS_HANDOFF_TOKEN_TTL'),

    /*
     * How long a signed-in session may go without being used, in minutes (Phase
     * 2 deliverable 13, decision 0026 section 7,
     * OpenTibbStack\Core\Identity\SessionDeadlines).
     *
     * Unset means 60 minutes. The limits are 5 to 120, and a value outside them
     * is **refused rather than clamped**: this decides how long an unattended
     * clinic screen stays able to reach medical records, and a platform that
     * quietly served two hours where an operator wrote ten is a platform whose
     * security setting is whatever the code felt like. A value that is not a
     * whole number of minutes is refused for the same reason.
     *
     * The clock is per host. An hour of work inside one practice does not keep
     * the central session alive, and does not keep another practice's session
     * alive either; each is reached by its own requests, and a session nobody
     * sends a request to is a session nobody is using. Max accepted that on
     * 2026-12-27.
     *
     * It must not exceed `session.lifetime`, which is the Redis TTL and the
     * cookie expiry: boot refuses when it does, because the store would drop the
     * session before this rule could end it and the end would be silent.
     */
    'session_idle_minutes' => env('OTS_SESSION_IDLE_MINUTES'),

    /*
     * How long a signed-in session may live however busy it is, in hours (Phase
     * 2 deliverable 13, decision 0026 section 7).
     *
     * Unset means 12 hours. The limits are 1 to 24, refused and not clamped, as
     * above.
     *
     * Measured from the **central** sign-in and never from the last request, so
     * that nobody stays signed in for ever by using the platform steadily. The
     * value travels to a practice host on the handoff token row
     * (`identity_handoff_token.session_started_at`), so entering a practice does
     * not start a second clock, and nothing in OTS may move it forward.
     *
     * It must be at least the idle limit, or the idle limit could never fire;
     * boot refuses when it is not. It needs no relation to `session.lifetime`,
     * because that TTL slides with every request.
     */
    'session_absolute_hours' => env('OTS_SESSION_ABSOLUTE_HOURS'),

];
