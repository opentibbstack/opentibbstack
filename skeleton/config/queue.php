<?php

declare(strict_types=1);

use OpenTibbStack\Core\Queue\OtsRedisQueue;
use OpenTibbStack\Core\Tenancy\TenantQueue;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Queue Connection Name
    |--------------------------------------------------------------------------
    |
    | Laravel's queue supports a variety of backends via a single, unified
    | API, giving you convenient access to each backend using identical
    | syntax for each. The default queue connection is defined below.
    |
    */

    /*
     * Redis, on the app server (decision 0002), from Phase 1 task T8. Not the
     * `database` connection: a job payload carries the data the job works on,
     * and the jobs table would sit in the landlord database where another
     * practice's request reaches it (AGENTS.md rule 8).
     *
     * A job dispatched while a tenant is current carries that tenant and makes
     * it current again before it runs — that is spatie's, configured in
     * config/multitenancy.php — and since task T9 it also sits on that tenant's
     * own queue: `ots-t-<id>`, or `ots-t-<id>:<lane>` for an explicit
     * `->onQueue('high')`. Central work goes on `ots-central`. So two practices'
     * jobs are two Redis lists (AGENTS.md rule 8), and a worker pointed at one
     * cannot see the other.
     */
    'default' => env('QUEUE_CONNECTION', 'redis'),

    /*
    |--------------------------------------------------------------------------
    | Queue Connections
    |--------------------------------------------------------------------------
    |
    | Here you may configure the connection options for every queue backend
    | used by your application. An example configuration is provided for
    | each backend supported by Laravel. You're also free to add more.
    |
    | Drivers: "sync", "database", "beanstalkd", "sqs", "redis",
    |          "deferred", "background", "null"
    |
    */

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 90),
            'after_commit' => false,
        ],

        'beanstalkd' => [
            'driver' => 'beanstalkd',
            'host' => env('BEANSTALKD_QUEUE_HOST', 'localhost'),
            'queue' => env('BEANSTALKD_QUEUE', 'default'),
            'retry_after' => (int) env('BEANSTALKD_QUEUE_RETRY_AFTER', 90),
            'block_for' => 0,
            'after_commit' => false,
        ],

        'sqs' => [
            'driver' => 'sqs',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'prefix' => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue' => env('SQS_QUEUE', 'default'),
            'suffix' => env('SQS_SUFFIX'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'after_commit' => false,
        ],

        /*
         * The OTS Redis queue (task T9). The driver is `ots-redis`, not
         * `redis`: OpenTibbStack\Core\Queue\OtsRedisQueue composes every queue
         * name from the current tenant, so a job cannot be pushed onto, or
         * popped from, a queue belonging to another practice. Laravel's own
         * `redis` driver is left registered and simply unused; the swap is
         * pinned by skeleton/tests/Feature/TenancyConfigTest.php.
         *
         * `queue` is **not** configurable, and that is deliberate. It is what a
         * plain `php artisan queue:work` with no `--queue` reads at start, and
         * OpenTibbStack\Core\Tenancy\SwitchTenantQueue keeps it in step with the
         * current tenant for that reader alone. Nothing enforces isolation
         * through it — the queue class never reads the connection's default —
         * so an operator who needs a worker on one tenant passes
         * `--queue=ots-t-<id>` rather than changing a configuration value. See
         * skeleton/README.md, "Queues and tenants".
         */
        'redis' => [
            'driver' => OtsRedisQueue::DRIVER,
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => TenantQueue::CENTRAL,
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 90),
            'block_for' => null,
            'after_commit' => false,
        ],

        'deferred' => [
            'driver' => 'deferred',
        ],

        'background' => [
            'driver' => 'background',
        ],

        /*
         * Laravel's stock `failover` connection, removed (Phase 1 task T8). It
         * fell back from `database` to `deferred`, which in OTS means putting
         * job payloads in the landlord database and then running the job inside
         * the dispatching request. A queue that cannot be reached is a platform
         * that is down: dispatching fails closed and the worker exits, rather
         * than quietly running a tenant's work in the wrong place (AGENTS.md
         * rules 7 and 8).
         *
         * Null rather than deleted, for the same reason as the cache store of
         * the same name: `queue.connections` is one of the keys Laravel merges
         * its own defaults into, so deleting it here would not remove it. With
         * an explicit null the queue manager refuses it — "The [failover] queue
         * connection has not been configured."
         */
        'failover' => null,

    ],

    /*
    |--------------------------------------------------------------------------
    | Job Batching
    |--------------------------------------------------------------------------
    |
    | The following options configure the database and table that store job
    | batching information. These options can be updated to any database
    | connection and table which has been defined by your application.
    |
    */

    'batching' => [
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'job_batches',
    ],

    /*
    |--------------------------------------------------------------------------
    | Failed Queue Jobs
    |--------------------------------------------------------------------------
    |
    | These options configure the behavior of failed queue job logging so you
    | can control how and where failed jobs are stored. Laravel ships with
    | support for storing failed jobs in a simple file or in a database.
    |
    | Supported drivers: "database-uuids", "dynamodb", "file", "null"
    |
    */

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'sqlite'),
        'table' => 'failed_jobs',
    ],

];
