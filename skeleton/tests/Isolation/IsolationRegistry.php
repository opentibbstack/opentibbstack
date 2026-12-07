<?php

declare(strict_types=1);

namespace Tests\Isolation;

use OpenTibbStack\Core\Tenancy\SwitchTenantDatabase;
use Tests\Isolation\Cases\TenantRowsIsolationCase;

/**
 * The one place a task says what it proved about tenant isolation, and what it
 * did not (Phase 1 deliverable 9, task T7).
 *
 * Three lists, each checked both ways by
 * `tests/Feature/Isolation/TenantIsolationCoverageTest.php` and
 * `tests/Feature/Isolation/TenantModelCoverageTest.php`:
 *
 *  - {@see cases()} — the surfaces that are wired and proved. The matrix runs
 *    every one of them against every tenant it built.
 *  - {@see pending()} — the surfaces that are not wired, each with a witness
 *    asserting that it really is not wired (see {@see PendingSurface}).
 *  - {@see coveredTenantModels()} — every tenant model that has an isolation
 *    case. A tenant model found in the source tree and missing from this list
 *    fails the suite.
 *
 * A hand-edited list rather than discovery, in the style of
 * `tests/Architecture/BypassAllowlistTest.php`: whoever adds a surface or a
 * tenant model has to edit this file, which puts the question in front of a
 * reviewer instead of leaving it to be noticed later.
 */
final class IsolationRegistry
{
    /**
     * Every switch-tenant task that may be registered, and the surface it
     * moves.
     *
     * This is the pin. `multitenancy.switch_tenant_tasks` must hold exactly
     * these classes: a task that is not here fails
     * `tests/Feature/Isolation/TenantIsolationCoverageTest.php`, whatever it is
     * called. The name-based witnesses on the pending surfaces stay as well —
     * they are what tells a specific surface it has been wired, in a message
     * aimed at whoever wired it — but a task named nothing in particular
     * ("MoveStuff", "TenantBootTask") would slip past every one of them. The pin
     * does not care about the name.
     *
     * A task listed here must point at a surface that is proved, never at one
     * declared pending: registering the task is what wires the surface, so the
     * two statements would contradict each other.
     *
     * @return array<class-string, IsolationSurface>
     */
    public static function switchTenantTaskSurfaces(): array
    {
        return [
            SwitchTenantDatabase::class => IsolationSurface::Database,
        ];
    }

    /**
     * The registered tasks that this registry does not account for.
     *
     * A pure function of the list it is given, so the coverage test can prove
     * the comparison bites by handing it a list with an extra task rather than
     * by waiting for task T8 to add one.
     *
     * @param  list<mixed>  $tasks  Whatever `multitenancy.switch_tenant_tasks`
     *                              holds, trusted no further than that.
     * @return list<string>
     */
    public static function unmappedSwitchTasks(array $tasks): array
    {
        $known = array_keys(self::switchTenantTaskSurfaces());

        $unmapped = [];

        foreach ($tasks as $task) {
            $name = is_string($task) ? $task : get_debug_type($task);

            if (! in_array($name, $known, true)) {
                $unmapped[] = $name;
            }
        }

        return $unmapped;
    }

    /**
     * The tasks this registry expects that are not registered.
     *
     * Checked so the pin cannot rot the other way: a task removed from
     * `config/multitenancy.php` while its surface is still claimed as proved
     * would leave the matrix testing a surface nothing switches.
     *
     * @param  list<mixed>  $tasks
     * @return list<string>
     */
    public static function missingSwitchTasks(array $tasks): array
    {
        $registered = array_map(
            static fn (mixed $task): string => is_string($task) ? $task : get_debug_type($task),
            $tasks,
        );

        return array_values(array_diff(array_keys(self::switchTenantTaskSurfaces()), $registered));
    }

    /**
     * The surfaces that are wired, and the case that proves each one.
     *
     * @return list<IsolationCase>
     */
    public static function cases(): array
    {
        return [
            new TenantRowsIsolationCase,
        ];
    }

    /**
     * The surfaces that are not wired yet, each with a witness that must hold
     * while that is still true.
     *
     * Every witness asserts two concrete absent things: that no switch-tenant
     * task for the surface is registered, and that the configured store is
     * still the shared one. Neither half is a general truth — both go false the
     * moment the surface is wired, and then the coverage test fails and says
     * what to do (see {@see PendingSurface::nowWiredMessage()}).
     *
     * @return list<PendingSurface>
     */
    public static function pending(): array
    {
        return [
            new PendingSurface(
                surface: IsolationSurface::Cache,
                reason: 'the cache is one shared store: no switch-tenant task moves it and nothing prefixes a key '
                    .'with the tenant',
                landsIn: 'Phase 1 task T8 (Redis, per-tenant cache)',
                witnessExpression: "no switch_tenant_tasks class matching /Cache/ AND config('cache.default') is a "
                    ."shared store AND config('cache.stores.tenant') is null",
                stillUnwired: static fn (): bool => self::noSwitchTaskMatching('Cache')
                    && self::sharedStore('cache.default', ['array', 'file', 'database', 'redis', 'memcached'])
                    && config('cache.stores.tenant') === null,
            ),
            new PendingSurface(
                surface: IsolationSurface::Session,
                reason: 'the session uses one shared driver: no switch-tenant task moves it and nothing scopes it to '
                    .'a tenant',
                landsIn: 'Phase 1 task T8 (sessions move with the cache onto Redis)',
                witnessExpression: "no switch_tenant_tasks class matching /Session/ AND config('session.driver') is a "
                    ."shared driver AND config('session.connection') is null",
                stillUnwired: static fn (): bool => self::noSwitchTaskMatching('Session')
                    && self::sharedStore('session.driver', ['array', 'file', 'cookie', 'database', 'redis'])
                    && config('session.connection') === null,
            ),
            new PendingSurface(
                surface: IsolationSurface::Queue,
                reason: 'the queue connection is shared and a job payload carries no tenant-scoped queue name; job '
                    .'tenancy itself is spatie\'s and is proved in task T9',
                landsIn: 'Phase 1 task T9 (tenant-aware jobs and schedule) on the Redis queue from task T8',
                witnessExpression: "no switch_tenant_tasks class matching /Queue/ AND config('queue.default') is a "
                    ."shared connection AND config('queue.connections.tenant') is null",
                stillUnwired: static fn (): bool => self::noSwitchTaskMatching('Queue')
                    && self::sharedStore('queue.default', ['sync', 'database', 'redis', 'beanstalkd', 'sqs'])
                    && config('queue.connections.tenant') === null,
            ),
            new PendingSurface(
                surface: IsolationSurface::Files,
                reason: 'file storage has one shared disk and no per-tenant path',
                landsIn: 'Phase 7 (file storage module, decision 0010)',
                witnessExpression: 'no switch_tenant_tasks class matching /Storage|Filesystem|Disk/ AND '
                    ."config('filesystems.default') is a shared disk AND config('filesystems.disks.tenant') is null",
                stillUnwired: static fn (): bool => self::noSwitchTaskMatching('Storage')
                    && self::noSwitchTaskMatching('Filesystem')
                    && self::noSwitchTaskMatching('Disk')
                    && self::sharedStore('filesystems.default', ['local', 'public', 's3'])
                    && config('filesystems.disks.tenant') === null,
            ),

            // The two below are on the list because a decision file's own text
            // calls the resource per-tenant, and MASTERPLAN assigns each to a
            // phase — Phase 3 deliverables 6 and 1, quoted in full in `landsIn`
            // rather than summarised, so nothing here is an inference. Neither
            // has any code or configuration in the repository yet, so each
            // witness names the concrete thing that is absent: no task, no
            // configuration key and no namespace in core.
            new PendingSurface(
                surface: IsolationSurface::SearchIndex,
                reason: 'decision 0006: "The in-memory index is per tenant and never shared." No search index exists '
                    .'yet: no task, no config key and no OpenTibbStack\Core\Search namespace',
                landsIn: 'Phase 3, deliverable 6: "In-memory search service on the app server for partial name '
                    .'search, rebuilt when data changes, never written to disk in readable form." (MASTERPLAN)',
                witnessExpression: "no switch_tenant_tasks class matching /Search/ AND config('ots.search') is null "
                    .'AND packages/core/src/Search does not exist',
                stillUnwired: static fn (): bool => self::noSwitchTaskMatching('Search')
                    && config('ots.search') === null
                    && ! is_dir(self::repositoryRoot().'/packages/core/src/Search'),
            ),
            new PendingSurface(
                surface: IsolationSurface::EncryptionKey,
                reason: 'decision 0005: "One key per tenant, wrapped by a master key on the app server outside the '
                    .'web root." Field encryption uses the application key today: no per-tenant key exists, no task, '
                    .'no config key and no OpenTibbStack\Core\Encryption namespace',
                landsIn: 'Phase 3, deliverable 1: "Key hierarchy: one master key on the app server outside the web '
                    .'root, one data key per tenant wrapped by the master key, one platform key for central data. '
                    .'Keys are versioned." (MASTERPLAN)',
                witnessExpression: "no switch_tenant_tasks class matching /Key|Encrypt/ AND config('ots.encryption') "
                    .'is null AND packages/core/src/Encryption does not exist',
                stillUnwired: static fn (): bool => self::noSwitchTaskMatching('Key')
                    && self::noSwitchTaskMatching('Encrypt')
                    && config('ots.encryption') === null
                    && ! is_dir(self::repositoryRoot().'/packages/core/src/Encryption'),
            ),
        ];
    }

    /**
     * Every tenant model that has an isolation case.
     *
     * Empty, because there are no tenant models until Phase 2: the tenant
     * migration folder is still empty — task T3a shipped the command that runs
     * it, not a migration — and
     * `OpenTibbStack\Core\Models\Tenant` holds nothing. The list is not vacuous
     * for all that — `tests/Feature/Isolation/TenantModelCoverageTest.php`
     * proves the detector reports an unregistered tenant model, against a
     * fixture, so the first real one cannot land unnoticed.
     *
     * @return list<class-string>
     */
    public static function coveredTenantModels(): array
    {
        return [];
    }

    /**
     * Whether no registered switch-tenant task has a class name containing
     * $needle.
     *
     * Matched on the configured list rather than on the resolved
     * TasksCollection, because the list is what a later task edits and what a
     * reviewer reads, and because a task that is registered but broken is still
     * a surface that claims to be wired.
     */
    private static function noSwitchTaskMatching(string $needle): bool
    {
        $tasks = config('multitenancy.switch_tenant_tasks');

        if (! is_array($tasks)) {
            return false;
        }

        foreach ($tasks as $task) {
            if (is_string($task) && str_contains($task, $needle)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the configured driver at $key is one of the shared ones listed.
     *
     * A value outside the list means something tenant-scoped has been
     * configured, or the suite is running against a store nobody checked, and
     * either way the pending entry has to be revisited.
     *
     * @param  list<string>  $shared
     */
    private static function sharedStore(string $key, array $shared): bool
    {
        $configured = config($key);

        return is_string($configured) && in_array($configured, $shared, true);
    }

    /**
     * The repository root, two levels above the skeleton.
     */
    private static function repositoryRoot(): string
    {
        return dirname(__DIR__, 3);
    }
}
