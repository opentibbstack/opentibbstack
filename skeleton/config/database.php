<?php

declare(strict_types=1);

use Pdo\Mysql;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('DB_CONNECTION', 'landlord'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | MySQL is the only engine OTS supports (decision 0001), so MySQL is the
    | only driver used here.
    |
    | The connection is named "landlord": it reaches the central database that
    | holds tenants, identities and other shared data (decision 0003). The
    | "tenant" connection is a template: it names no database and carries no
    | credentials, and the switch-tenant task fills all three at runtime from
    | the current tenant's own row. A tenant database or connection is never
    | named by hand in application code (AGENTS.md rule 5).
    |
    */

    'connections' => [

        'landlord' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'ots_landlord'),
            'username' => env('DB_USERNAME', 'ots'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            /*
             * Binding values stay out of exception messages.
             *
             * Without this Laravel substitutes every binding into the statement
             * it reports, so one failing write puts the row it was writing into
             * the exception message, and from there into the log, the console
             * and any exception this one is attached to (AGENTS.md rules 11 and
             * 12). Hardcoded rather than read from the environment: no
             * deployment of OTS wants practice or patient data in an exception
             * message, so there is nothing to switch.
             *
             * It masks the bindings and nothing else. The host, the port and the
             * database name are appended by
             * Illuminate\Database\QueryException::formatConnectionDetails()
             * whatever this is set to, which is why code that catches a
             * QueryException must still not attach it to an exception of its
             * own — see OpenTibbStack\Core\Tenancy\SubdomainTenantFinder and
             * OpenTibbStack\Core\Tenancy\CreateTenant.
             */
            'mask_bindings_in_exception_messages' => true,
            /*
             * Multi-statement execution is off.
             *
             * The statement policy already refuses a string holding more than
             * one statement when it names an append-only table (AGENTS.md rule
             * 20). Switching the driver feature off as well means a second
             * statement cannot travel in one string at all, on any table,
             * whatever reads it first. Nothing in OTS sends two statements in
             * one string, so there is nothing to give up.
             *
             * This is a connect-time flag, so it belongs in the options and
             * cannot be set on an open connection. It is added after
             * array_filter() because the filter would drop a false value.
             */
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) + [Mysql::ATTR_MULTI_STATEMENTS => false] : [],
        ],

        /*
         * The tenant connection template.
         *
         * Three values are deliberately empty and are never configured through
         * the environment: the database name, the username and the password.
         * Each tenant has its own database and its own MySQL user that can
         * reach only that database (decision 0003), so all three belong to the
         * tenant row and nowhere else. The switch-tenant task sets them when a
         * tenant is made current (Phase 1 deliverable 5), reading the password
         * through the TenantDatabasePassword cast.
         *
         * There is no fallback on purpose. A development fallback to the
         * landlord credentials would make a missing tenant look like a working
         * connection to whichever database the driver picked, which is the one
         * failure mode that must never be quiet. Using this connection with no
         * current tenant must throw: that is a requirement on the
         * switch-tenant task, and tests/Feature/TenancyConfigTest.php asserts
         * that this template holds no credentials for it to fall back to.
         *
         * Host and port do come from the environment: in production the tenant
         * databases live on the database server described in decision 0002,
         * which is reached over the private network and is not where the
         * application runs.
         */
        'tenant' => [
            'driver' => 'mysql',
            'host' => env('DB_TENANT_HOST', env('DB_HOST', '127.0.0.1')),
            'port' => env('DB_TENANT_PORT', env('DB_PORT', '3306')),
            'database' => '',
            'username' => '',
            'password' => '',
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            /*
             * Binding values stay out of exception messages, as on the landlord
             * connection above, and it matters most here: every binding on this
             * connection is one practice's data (AGENTS.md rule 11). As there,
             * it masks the bindings only — Laravel appends the host, the port
             * and the database name whatever this is set to.
             */
            'mask_bindings_in_exception_messages' => true,
            /*
             * Multi-statement execution is off.
             *
             * The statement policy already refuses a string holding more than
             * one statement when it names an append-only table (AGENTS.md rule
             * 20). Switching the driver feature off as well means a second
             * statement cannot travel in one string at all, on any table,
             * whatever reads it first. Nothing in OTS sends two statements in
             * one string, so there is nothing to give up.
             *
             * This is a connect-time flag, so it belongs in the options and
             * cannot be set on an open connection. It is added after
             * array_filter() because the filter would drop a false value.
             */
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) + [Mysql::ATTR_MULTI_STATEMENTS => false] : [],
        ],

        /*
         * The provisioning connection.
         *
         * Creating a tenant means CREATE DATABASE, CREATE USER and GRANT, and
         * none of them can run on the `tenant` connection: that connection
         * refuses to resolve while it is blank, and it is blank until a tenant
         * is current, which cannot happen before that tenant's database exists.
         *
         * It is deliberately not the landlord connection either. The account
         * this connects as holds CREATE USER, which on MySQL can alter any
         * non-SUPER account on the server, and GRANT OPTION, which can hand
         * privileges out. That is an operator credential, used by the
         * ots:create-tenant command and by later provisioning jobs, and it must
         * never be the credential that serves web requests (decision 0002).
         *
         * DB_PROVISION_* falls back to the landlord DB_* values only when the
         * application environment is local or testing. In every other
         * environment a missing host, database or username is a refusal that
         * names the variables to set — see
         * OpenTibbStack\Core\Database\ProvisioningConnection, which resolves
         * this connection when a tenant is being created rather than at boot.
         */
        'provisioning' => [
            'driver' => 'mysql',
            'url' => env('DB_PROVISION_URL'),
            'host' => env('DB_PROVISION_HOST'),
            'port' => env('DB_PROVISION_PORT'),
            'database' => env('DB_PROVISION_DATABASE'),
            'username' => env('DB_PROVISION_USERNAME'),
            'password' => env('DB_PROVISION_PASSWORD'),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            /*
             * Binding values stay out of exception messages, as on the two
             * connections above. Little on this connection is bound — its
             * statements are identifiers, which no driver accepts as parameters
             * — so this is the weakest of the three, and it is not what keeps
             * the one statement that carries a generated password out of a
             * message: that statement's credential is in its *text*, which this
             * setting does not touch. OpenTibbStack\Core\Database\
             * TenantDatabaseProvisioner reads the driver's own reason off the
             * PDOException underneath instead.
             */
            'mask_bindings_in_exception_messages' => true,
            /*
             * Multi-statement execution is off, for the same reason as the two
             * connections above: a second statement cannot travel in one
             * string at all. It matters most here, because this is the one
             * connection that runs statements no query builder could express.
             */
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) + [Mysql::ATTR_MULTI_STATEMENTS => false] : [],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as Memcached. You may define your connection settings here.
    |
    */

    'redis' => [

        /*
         * predis, the pure-PHP client, rather than the phpredis extension: it
         * is the approved dependency and it needs nothing installed on the app
         * server beyond Composer, so a host that can run OTS can reach Redis.
         */
        'client' => env('REDIS_CLIENT', 'predis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),

            /*
             * This deployment's namespace on this Redis. It has no default, and
             * it is deliberately no longer derived from APP_NAME: the client
             * puts it in front of every key, including the platform-wide
             * migration lock (Phase 1 task T8), so two app servers that
             * disagreed about APP_NAME would compute two different lock keys
             * and could both migrate. RedisRequirements refuses to boot without
             * it outside the local and testing environments.
             */
            'prefix' => env('REDIS_PREFIX'),

            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

    ],

];
