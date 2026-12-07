<?php

declare(strict_types=1);

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Cache Store
    |--------------------------------------------------------------------------
    |
    | This option controls the default cache store that will be used by the
    | framework. This connection is utilized if another isn't explicitly
    | specified when running a cache operation inside the application.
    |
    */

    /*
     * Redis, on the app server (decision 0002). Not the `database` store: its
     * table would sit in the landlord database, where one practice's cache
     * entries are reachable from another practice's request; and not `file`,
     * which is one directory per app server, so two app servers would hold two
     * different caches and the platform-wide migration lock would not be
     * platform-wide (AGENTS.md rule 8, Phase 1 task T8).
     *
     * OpenTibbStack\Core\Tenancy\SwitchTenantCache moves this store's key
     * prefix to the current tenant, so every Cache:: call in a tenant request
     * is tenant-scoped without the caller doing anything. A store that cannot
     * be prefixed makes that task a silent no-op, so it throws instead, and
     * RedisRequirements refuses to boot on anything but Redis outside the local
     * and testing environments.
     */
    'default' => env('CACHE_STORE', 'redis'),

    /*
    |--------------------------------------------------------------------------
    | Cache Stores
    |--------------------------------------------------------------------------
    |
    | Here you may define all of the cache "stores" for your application as
    | well as their drivers. You may even define multiple stores for the
    | same cache driver to group types of items stored in your caches.
    |
    | Supported drivers: "array", "database", "file", "memcached",
    |                    "redis", "dynamodb", "storage", "octane",
    |                    "session", "null"
    |
    */

    'stores' => [

        'array' => [
            'driver' => 'array',
            'serialize' => false,
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_CACHE_CONNECTION'),
            'table' => env('DB_CACHE_TABLE', 'cache'),
            'lock_connection' => env('DB_CACHE_LOCK_CONNECTION'),
            'lock_table' => env('DB_CACHE_LOCK_TABLE'),
        ],

        'file' => [
            'driver' => 'file',
            'path' => storage_path('framework/cache/data'),
            'lock_path' => storage_path('framework/cache/locks'),
        ],

        'storage' => [
            'driver' => 'storage',
            'disk' => env('CACHE_STORAGE_DISK'),
            'path' => env('CACHE_STORAGE_PATH', 'framework/cache/data'),
        ],

        'memcached' => [
            'driver' => 'memcached',
            'persistent_id' => env('MEMCACHED_PERSISTENT_ID'),
            'sasl' => [
                env('MEMCACHED_USERNAME'),
                env('MEMCACHED_PASSWORD'),
            ],
            'options' => [
                // Memcached::OPT_CONNECT_TIMEOUT => 2000,
            ],
            'servers' => [
                [
                    'host' => env('MEMCACHED_HOST', '127.0.0.1'),
                    'port' => env('MEMCACHED_PORT', 11211),
                    'weight' => 100,
                ],
            ],
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_CACHE_CONNECTION', 'cache'),
            'lock_connection' => env('REDIS_CACHE_LOCK_CONNECTION', 'default'),
        ],

        /*
         * The store the mandatory migration lock lives on, and nothing else
         * (Phase 1 task T8, OpenTibbStack\Core\Console\MigrationLock).
         *
         * Two things here are the whole point of a separate store, and both are
         * about the lock resolving to the same Redis key on every app server:
         *
         *  - the prefix is empty, and declared rather than left out. Laravel
         *    builds a lock key as the store's prefix plus the lock name, and
         *    `cache.prefix` below is derived from APP_NAME, which two app
         *    servers can disagree about.
         *  - nothing switches this prefix. SwitchTenantCache moves the default
         *    store's prefix with the current tenant, so a lock taken there
         *    would have a different key depending on whether a tenant happened
         *    to be current.
         *
         * It is not configurable by environment variable: there is no
         * deployment in which a different answer is right, and
         * RedisRequirements refuses to boot if this store is missing, is not
         * Redis, or carries a prefix.
         */
        'ots_locks' => [
            'driver' => 'redis',
            'connection' => 'default',
            'lock_connection' => 'default',
            'prefix' => '',
        ],

        'dynamodb' => [
            'driver' => 'dynamodb',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'table' => env('DYNAMODB_CACHE_TABLE', 'cache'),
            'endpoint' => env('DYNAMODB_ENDPOINT'),
        ],

        'octane' => [
            'driver' => 'octane',
        ],

        /*
         * Laravel's stock `failover` store, removed (Phase 1 task T8). It fell
         * back from `database` to `array`, which in OTS means falling back to
         * the landlord database and then to a per-process cache: the first puts
         * one practice's entries where another practice's request reaches them,
         * and the second silently empties whatever the cache was holding. A
         * cache that cannot be reached is a platform that is down, the same as a
         * landlord database that cannot be reached, and it fails closed
         * (AGENTS.md rule 8).
         *
         * Set to null rather than deleted, and that is not a style choice:
         * `cache.stores` is one of the keys Laravel merges its own default
         * configuration into (`LoadConfiguration::mergeableOptions()`), so a
         * store simply deleted from this file comes straight back from the
         * framework's config. An explicit null wins the merge, and the cache
         * manager then refuses the store by name.
         */
        'failover' => null,

    ],

    /*
    |--------------------------------------------------------------------------
    | Cache Key Prefix
    |--------------------------------------------------------------------------
    |
    | When utilizing the APC, database, memcached, Redis, and DynamoDB cache
    | stores, there might be other applications using the same cache. For
    | that reason, you may prefix every cache key to avoid collisions.
    |
    */

    'prefix' => env('CACHE_PREFIX', Str::slug((string) env('APP_NAME', 'laravel')).'-cache-'),

    /*
    |--------------------------------------------------------------------------
    | Serializable Classes
    |--------------------------------------------------------------------------
    |
    | This value determines the classes that can be unserialized from cache
    | storage. By default, no PHP classes will be unserialized from your
    | cache to prevent gadget chain attacks if your APP_KEY is leaked.
    |
    */

    'serializable_classes' => false,

];
