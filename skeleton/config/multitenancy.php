<?php

declare(strict_types=1);

use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\CallQueuedClosure;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Queue\MakeQueueTenantAware;
use OpenTibbStack\Core\Tenancy\SubdomainTenantFinder;
use OpenTibbStack\Core\Tenancy\SwitchTenantCache;
use OpenTibbStack\Core\Tenancy\SwitchTenantDatabase;
use OpenTibbStack\Core\Tenancy\SwitchTenantQueue;
use OpenTibbStack\Core\Tenancy\SwitchTenantSession;
use Spatie\Multitenancy\Actions\ForgetCurrentTenantAction;
use Spatie\Multitenancy\Actions\MakeTenantCurrentAction;
use Spatie\Multitenancy\Actions\MigrateTenantAction;
use Spatie\Multitenancy\Jobs\NotTenantAware;
use Spatie\Multitenancy\Jobs\TenantAware;

/*
|--------------------------------------------------------------------------
| Multitenancy
|--------------------------------------------------------------------------
|
| Tenancy runs on spatie/laravel-multitenancy v4 (decision 0003): one database
| per tenant, reached through a unique subdomain, with a landlord database for
| tenants, identities and other shared data.
|
| After Phase 1 task T8 a request resolves its tenant from the subdomain, makes
| it current, and three things follow it: the tenant database connection, which
| is pointed at that tenant's own database as that tenant's own MySQL user, and
| the cache and the session, which move to that tenant's own key prefix in Redis.
| The queue and the file storage path still do not follow a tenant. Each piece
| lands with the task that can also prove isolation for it (AGENTS.md rules 7
| to 9).
|
| OTS writes its own finder and its own switching tasks, under
| OpenTibbStack\Core\Tenancy, which is the one namespace exempt from the
| ots.landlordTenantMix rule (decision 0014 section 5).
|
*/

return [

    /*
     * Which tenant is current for a request (Phase 1 deliverable 2, task T5).
     *
     * Spatie's own DomainTenantFinder is not used: it matches a `domain`
     * column against the whole host, and OTS stores a `subdomain` and resolves
     * it under the central domain in config/ots.php. The OTS finder reads the
     * Host header only, never user input and never a forwarded header
     * (decision 0003), checks the label through the same ChecksSubdomain rules
     * the creation command uses, and looks it up once per request on the unique
     * `subdomain` column.
     *
     * Spatie determines the tenant while the service providers boot, which it
     * skips for console processes. OTS also runs its ResolveTenant middleware
     * first in the global stack, which is what applies the host rule and what
     * resolves the tenant in a console process. The finder memoises its answer
     * on the request, so the landlord database is asked once either way.
     *
     * A tenant of any state resolves here. What a state permits is enforced by
     * tasks T10 and T11.
     */
    'tenant_finder' => SubdomainTenantFinder::class,

    /*
     * Fields the tenants:artisan command matches a --tenant value on.
     *
     * The command ORs these fields, so `--tenant=demo` and `--tenant=7` both
     * select one tenant. `subdomain` is here because it is how a human names a
     * practice and because it is plain, unique and indexed.
     *
     * Nothing else is listed and nothing else should be. Every remaining column
     * is either a credential or infrastructure (`database`, `db_username`,
     * `db_password`), or a status word that would select many tenants at once
     * (`state`), which is not what naming a tenant on the command line means.
     */
    'tenant_artisan_search_fields' => [
        'id',
        'subdomain',
    ],

    /*
     * What happens when a tenant is made current.
     *
     * Four tasks after Phase 1 task T9: the database connection follows the
     * tenant, and so do the cache, the session and the queue. The one
     * tenant-scoped resource in AGENTS.md rule 8 that is left — the file storage
     * path — gets its own OTS task here in Phase 7, with the test that proves
     * tenant A cannot reach tenant B through it. A borrowed vendor task that
     * covered one of them without that proof would look like tenancy while
     * leaking across tenants.
     *
     * SwitchTenantQueue is the odd one out and its own docblock says so at
     * length: it writes the current tenant's queue name into configuration,
     * which is what a plain `queue:work` reads at start, and it **enforces
     * nothing**. What keeps one practice's jobs off another's list is the
     * `ots-redis` queue driver in config/queue.php, because a value baked into a
     * queue connection when it was first resolved cannot follow a tenant —
     * QueueManager caches connections and cannot purge one. The task is
     * registered here anyway so the queue appears in the isolation registry
     * alongside the other surfaces.
     *
     * The session has a task of its own, and the reason is worth recording. Task
     * T8 expected it to follow the cache, since Laravel builds the Redis session
     * handler from the cache store. The handler does not hold that store: it
     * holds a clone — SessionManager clones the repository and
     * Illuminate\Cache\Repository::__clone() clones the store — so the cache
     * task's prefix never reaches a session key. Measured both ways, with the
     * handler built before and after the tenant became current, in
     * skeleton/tests/Feature/TenantCachePrefixTest.php.
     *
     * Spatie's PrefixCacheTask, SwitchTenantDatabaseTask and
     * SwitchRouteCacheTask are not used. SwitchTenantDatabaseTask sets only
     * the database name on the tenant connection, and in OTS each tenant also
     * has its own MySQL user (decision 0003), so the OTS task sets the
     * username and password from the tenant row as well, reading the password
     * through the TenantDatabasePassword cast. PrefixCacheTask prefixes the
     * default store from the tenant's key, but with its own separator
     * convention, and it resets to the empty prefix rather than to a central
     * one, which would put a process that has forgotten its tenant in the same
     * key space a tenant writes into.
     *
     * The task validates all three values before it writes any of them, so a
     * broken tenant row never leaves the connection half filled, and it purges
     * the connection rather than reconnecting: the next use re-resolves it,
     * which is also what re-attaches the OTS statement policy to it. An
     * unreachable tenant database therefore surfaces as a QueryException at
     * first use rather than when the tenant is made current.
     *
     * Using the tenant connection with no current tenant throws. The connection
     * template in config/database.php carries no database name and no
     * credentials, so there is nothing to fall back to, and the refusal is an
     * explicit OTS exception from a connection resolver rather than a
     * connection attempt that happens to fail in the driver. On forget, the
     * connection goes back to that template.
     *
     * Laravel Octane is not installed in this skeleton. Spatie makes the tenant
     * current on RequestReceived and forgets it on RequestTerminated when it
     * is, which runs the task and its reset per request; nothing here assumes
     * either way.
     */
    'switch_tenant_tasks' => [
        SwitchTenantDatabase::class,
        SwitchTenantCache::class,
        SwitchTenantSession::class,
        SwitchTenantQueue::class,
    ],

    /*
     * The model that holds a tenant's configuration.
     *
     * The OTS landlord model, on the landlord `tenants` table (Phase 1
     * deliverable 1, task T3). It holds the tenant's database name and its
     * MySQL credentials, with the password encrypted through the
     * TenantDatabasePassword cast, and its state as a TenantState enum.
     *
     * Spatie's own Tenant model is not used: it carries no casts, so it would
     * report the encrypted password as the password. TenancyServiceProvider
     * refuses to boot if this key points anywhere but this model or a subclass
     * of it.
     */
    'tenant_model' => Tenant::class,

    /*
     * A job dispatched while a tenant is current carries that tenant and makes
     * it current again before it runs (AGENTS.md rule 7). Tenant-aware by
     * default, so a new job is bound to its tenant unless it opts out.
     */
    'queues_are_tenant_aware_by_default' => true,

    /*
     * The connection that reaches a tenant database.
     *
     * Named rather than left null: null means "the default connection", which
     * here is the landlord connection, so a tenant query would silently run on
     * the central database. The template connection itself is in
     * config/database.php and names no database (AGENTS.md rule 5).
     */
    'tenant_database_connection_name' => 'tenant',

    /*
     * The connection that reaches the landlord database. Named for the same
     * reason: the central side is never reached by whatever `default` happens
     * to be at the time.
     */
    'landlord_database_connection_name' => 'landlord',

    /*
     * Where the current tenant is kept, in the context and in the container.
     * Both are the package defaults; OTS has no reason to differ.
     */
    'current_tenant_context_key' => 'tenantId',

    'current_tenant_container_key' => 'currentTenant',

    /*
     * Route caching shared between tenants. Off: it belongs to spatie's
     * SwitchRouteCacheTask, which OTS does not use.
     */
    'shared_routes_cache' => false,

    /*
     * The package's own actions. Left at the package defaults. If OTS needs to
     * change how a tenant is made current, the replacement extends the default
     * action and is registered here.
     */
    'actions' => [
        'make_tenant_current_action' => MakeTenantCurrentAction::class,
        'forget_current_tenant_action' => ForgetCurrentTenantAction::class,

        /*
         * The OTS subclass (task T9). It inherits everything about carrying a
         * tenant with a job and overrides one method, findTenant(), so that a
         * job which cannot run as its own tenant is **failed and recorded**
         * rather than deleted. The package's own implementation calls
         * $job->delete() before throwing, and Job::fail() is a no-op on a
         * deleted job, so a refused job leaves no failed_jobs row, fires no
         * JobFailed event and runs no failed() callback. The override also adds
         * the two checks the package does not have: the queue the job arrived on
         * must agree with the tenant in its payload, and the tenant's state must
         * permit background work.
         */
        'make_queue_tenant_aware_action' => MakeQueueTenantAware::class,

        'migrate_tenant' => MigrateTenantAction::class,
    ],

    /*
     * How the package unwraps a queued job to find the job class. Package
     * defaults: these are Laravel's own wrappers, and OTS adds no wrapper of
     * its own.
     */
    'queueable_to_job' => [
        SendQueuedMailable::class => 'mailable',
        SendQueuedNotifications::class => 'notification',
        CallQueuedClosure::class => 'closure',
        CallQueuedListener::class => 'class',
        BroadcastEvent::class => 'event',
    ],

    /*
     * The interfaces a job implements to opt in or out of tenancy. Package
     * defaults.
     */
    'tenant_aware_interface' => TenantAware::class,

    'not_tenant_aware_interface' => NotTenantAware::class,

    /*
     * Per-job overrides for jobs that cannot implement either interface, for
     * example a job inside a dependency. Empty: with
     * queues_are_tenant_aware_by_default on, a job that needs tenancy already
     * has it, and anything listed in not_tenant_aware_jobs is an isolation
     * exception that has to be argued for in review.
     */
    'tenant_aware_jobs' => [],

    'not_tenant_aware_jobs' => [],

];
