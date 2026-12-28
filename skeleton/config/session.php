<?php

declare(strict_types=1);

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Session Driver
    |--------------------------------------------------------------------------
    |
    | This option determines the default session driver that is utilized for
    | incoming requests. Laravel supports a variety of storage options to
    | persist session data. Database storage is a great default choice.
    |
    | Supported: "file", "cookie", "database", "memcached",
    |            "redis", "dynamodb", "array"
    |
    */

    /*
     * Redis, on the app server (decision 0002), from Phase 1 task T8. Not
     * `database`, whose table would sit in the landlord database where another
     * practice's request reaches it, and not `file` or `cookie`, which are per
     * app server.
     *
     * Sessions follow the current tenant through
     * OpenTibbStack\Core\Tenancy\SwitchTenantSession, which sets the tenant's
     * key prefix on the store the session handler holds. That is a task of its
     * own rather than a side effect of the cache task: the handler holds its own
     * copy of the cache store — SessionManager clones the repository and
     * Illuminate\Cache\Repository::__clone() clones the store — so the cache
     * task's prefix never reaches a session key (AGENTS.md rule 8).
     */
    'driver' => env('SESSION_DRIVER', 'redis'),

    /*
    |--------------------------------------------------------------------------
    | Session Lifetime
    |--------------------------------------------------------------------------
    |
    | Here you may specify the number of minutes that you wish the session
    | to be allowed to remain idle before it expires. If you want them
    | to expire immediately when the browser is closed then you may
    | indicate that via the expire_on_close configuration option.
    |
    */

    /*
     * One day, and this is the **store's** lifetime rather than the session's
     * (Phase 2 deliverable 13, task T17, decision 0026 section 7).
     *
     * Measured in Laravel 13.46.0, not assumed: this value is the Redis TTL
     * (Illuminate\Session\CacheBasedSessionHandler::write() puts with
     * `$minutes * 60`, and SessionManager::createCacheHandler() takes `$minutes`
     * from here) and it is the cookie's expiry
     * (StartSession::addCookieToResponse()). Both are re-armed on every single
     * request, because Store::save() writes with no dirty check. So on its own it
     * is a sliding window and nothing more.
     *
     * What ends a session is OpenTibbStack\Core\Identity\EnforceSessionLifetime:
     * an idle limit (OTS_SESSION_IDLE_MINUTES), an absolute limit
     * (OTS_SESSION_ABSOLUTE_HOURS) and the credential version. This value only
     * has to outlive the idle limit, and OTS refuses to boot when it does not —
     * a store that dropped a session before the idle rule could end it would make
     * the end silent and unaudited, and would leave a practice host answering the
     * neutral not-found page where it should be sending the person back to sign
     * in with one sentence.
     *
     * 1440 rather than Laravel's 120 for exactly that last reason: somebody who
     * comes back the next morning should be told their session ended, not told
     * the address does not exist.
     */
    'lifetime' => (int) env('SESSION_LIFETIME', 1440),

    'expire_on_close' => env('SESSION_EXPIRE_ON_CLOSE', false),

    /*
    |--------------------------------------------------------------------------
    | Session Encryption
    |--------------------------------------------------------------------------
    |
    | This option allows you to easily specify that all of your session data
    | should be encrypted before it's stored. All encryption is performed
    | automatically by Laravel and you may use the session like normal.
    |
    */

    'encrypt' => env('SESSION_ENCRYPT', false),

    /*
    |--------------------------------------------------------------------------
    | Session File Location
    |--------------------------------------------------------------------------
    |
    | When utilizing the "file" session driver, the session files are placed
    | on disk. The default storage location is defined here; however, you
    | are free to provide another location where they should be stored.
    |
    */

    'files' => storage_path('framework/sessions'),

    /*
    |--------------------------------------------------------------------------
    | Session Database Connection
    |--------------------------------------------------------------------------
    |
    | When using the "database" or "redis" session drivers, you may specify a
    | connection that should be used to manage these sessions. This should
    | correspond to a connection in your database configuration options.
    |
    */

    /*
     * The same Redis connection the cache store uses, so sessions and cache
     * entries sit in one Redis database rather than two. Named rather than left
     * null: null means the default connection, and
     * SessionManager::createRedisDriver() sets this value on the session's own
     * copy of the store, so leaving it unset would silently put sessions in
     * database 0 while the cache is in database 1.
     */
    'connection' => env('SESSION_CONNECTION', 'cache'),

    /*
    |--------------------------------------------------------------------------
    | Session Database Table
    |--------------------------------------------------------------------------
    |
    | When using the "database" session driver, you may specify the table to
    | be used to store sessions. Of course, a sensible default is defined
    | for you; however, you're welcome to change this to another table.
    |
    */

    'table' => env('SESSION_TABLE', 'sessions'),

    /*
    |--------------------------------------------------------------------------
    | Session Cache Store
    |--------------------------------------------------------------------------
    |
    | When using one of the framework's cache driven session backends, you may
    | define the cache store which should be used to store the session data
    | between requests. This must match one of your defined cache stores.
    |
    | Affects: "dynamodb", "memcached", "redis"
    |
    */

    'store' => env('SESSION_STORE'),

    /*
    |--------------------------------------------------------------------------
    | Session Sweeping Lottery
    |--------------------------------------------------------------------------
    |
    | Some session drivers must manually sweep their storage location to get
    | rid of old sessions from storage. Here are the chances that it will
    | happen on a given request. By default, the odds are 2 out of 100.
    |
    */

    'lottery' => [2, 100],

    /*
    |--------------------------------------------------------------------------
    | Session Cookie Name
    |--------------------------------------------------------------------------
    |
    | Here you may change the name of the session cookie that is created by
    | the framework. Typically, you should not need to change this value
    | since doing so does not grant a meaningful security improvement.
    |
    */

    'cookie' => env(
        'SESSION_COOKIE',
        Str::slug((string) env('APP_NAME', 'laravel')).'-session'
    ),

    /*
    |--------------------------------------------------------------------------
    | Session Cookie Path
    |--------------------------------------------------------------------------
    |
    | The session cookie path determines the path for which the cookie will
    | be regarded as available. Typically, this will be the root path of
    | your application, but you're free to change this when necessary.
    |
    */

    'path' => env('SESSION_PATH', '/'),

    /*
    |--------------------------------------------------------------------------
    | Session Cookie Domain
    |--------------------------------------------------------------------------
    |
    | This value determines the domain and subdomains the session cookie is
    | available to. By default, the cookie will be available to the root
    | domain without subdomains. Typically, this shouldn't be changed.
    |
    */

    'domain' => env('SESSION_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | HTTPS Only Cookies
    |--------------------------------------------------------------------------
    |
    | By setting this option to true, session cookies will only be sent back
    | to the server if the browser has a HTTPS connection. This will keep
    | the cookie from being sent to you when it can't be done securely.
    |
    */

    /*
     * Unset here, and refused at boot outside `local` and `testing` (Phase 2
     * task T17, OpenTibbStack\Core\Tenancy\SecureCookieScope). The cookie carries
     * a signed-in identity, so in production it must be marked secure; on a
     * development machine serving plain HTTP a secure cookie would never come
     * back, so every sign-in would appear to work and no session would survive a
     * redirect.
     */
    'secure' => env('SESSION_SECURE_COOKIE'),

    /*
    |--------------------------------------------------------------------------
    | HTTP Access Only
    |--------------------------------------------------------------------------
    |
    | Setting this value to true will prevent JavaScript from accessing the
    | value of the cookie and the cookie will only be accessible through
    | the HTTP protocol. It's unlikely you should disable this option.
    |
    */

    'http_only' => env('SESSION_HTTP_ONLY', true),

    /*
    |--------------------------------------------------------------------------
    | Same-Site Cookies
    |--------------------------------------------------------------------------
    |
    | This option determines how your cookies behave when cross-site requests
    | take place, and can be used to mitigate CSRF attacks. By default, we
    | will set this value to "lax" to permit secure cross-site requests.
    |
    | See: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Set-Cookie#samesitesamesite-value
    |
    | Supported: "lax", "strict", "none", null
    |
    */

    /*
     * `lax`, and refused at boot if it is anything else (Phase 2 task T17,
     * OpenTibbStack\Core\Tenancy\SecureCookieScope). It is load bearing rather
     * than a default: the handoff's fourth leg is a cross-host POST from the
     * central host into a practice host carrying that practice's own session
     * cookie, and `lax` is what sends it (decision 0024 section 6). `strict`
     * would drop it and break entering a practice; `none` would send the cookie
     * on any cross-site POST, and that POST is the one path in OTS exempt from
     * the CSRF check.
     */
    'same_site' => env('SESSION_SAME_SITE', 'lax'),

    /*
    |--------------------------------------------------------------------------
    | Partitioned Cookies
    |--------------------------------------------------------------------------
    |
    | Setting this value to true will tie the cookie to the top-level site for
    | a cross-site context. Partitioned cookies are accepted by the browser
    | when flagged "secure" and the Same-Site attribute is set to "none".
    |
    */

    'partitioned' => env('SESSION_PARTITIONED_COOKIE', false),

    /*
    |--------------------------------------------------------------------------
    | Session Serialization
    |--------------------------------------------------------------------------
    |
    | This value controls the serialization strategy for session data, which
    | is JSON by default. Setting this to "php" allows the storage of PHP
    | objects in the session but can make an application vulnerable to
    | "gadget chain" serialization attacks if the APP_KEY is leaked.
    |
    | Supported: "json", "php"
    |
    */

    'serialization' => 'json',

];
