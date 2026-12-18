<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core;

use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Command;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use OpenTibbStack\Core\Access\PermissionCatalogue;
use OpenTibbStack\Core\Access\RoleGrants;
use OpenTibbStack\Core\Audit\ActorResolver;
use OpenTibbStack\Core\Audit\AuditLog;
use OpenTibbStack\Core\Audit\OsUser;
use OpenTibbStack\Core\Console\AddIdentityMembershipCommand;
use OpenTibbStack\Core\Console\BlockedLaravelDatabaseCommand;
use OpenTibbStack\Core\Console\CreateIdentityCommand;
use OpenTibbStack\Core\Console\CreateTenantCommand;
use OpenTibbStack\Core\Console\MakeMigrationCommand;
use OpenTibbStack\Core\Console\MigrateLandlordCommand;
use OpenTibbStack\Core\Console\MigrateLandlordRollbackCommand;
use OpenTibbStack\Core\Console\MigrateLandlordStatusCommand;
use OpenTibbStack\Core\Console\MigrateTenantsCommand;
use OpenTibbStack\Core\Console\SetTenantStateCommand;
use OpenTibbStack\Core\Console\TenantOrphansCommand;
use OpenTibbStack\Core\Console\TenantStatusCommand;
use OpenTibbStack\Core\Contracts\PermissionRegistry;
use OpenTibbStack\Core\Contracts\WritesAudit;
use OpenTibbStack\Core\Database\StatementGuard;
use OpenTibbStack\Core\Database\StatementPolicy;
use OpenTibbStack\Core\Database\StatementRule;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Tenancy\TenancyServiceProvider;

/**
 * Service provider for the framework core package.
 *
 * Registered through Laravel package discovery, not through the skeleton's
 * bootstrap/providers.php, so an app that pulls in the package gets the core
 * wiring without editing its own bootstrap files.
 *
 * Encryption and the developer layer bind here in later phases. Tenancy
 * has its own provider, registered below, because the tenancy namespace carries
 * its own architecture exemption (decision 0014 section 5) and keeping its
 * wiring in one file keeps that boundary visible.
 */
final class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Core::class, static fn (): Core => new Core);

        $this->app->singleton(StatementPolicy::class, static fn (Application $app): StatementPolicy => new StatementPolicy(
            static fn (): string => $app->environment(),
        ));

        $this->app->singleton(StatementGuard::class);

        $this->registerAuditLog();

        $this->registerPermissions();

        $this->app->register(TenancyServiceProvider::class);
    }

    public function boot(): void
    {
        $this->guardStatements();

        if ($this->app->runningInConsole()) {
            $this->registerCommands();
        }
    }

    /**
     * Bind the central audit log (AGENTS.md rules 18 to 20, task T-A2).
     *
     * One singleton, reached through the WritesAudit contract so that an
     * application can replace it, and bound by its own class name as well
     * because the tolerant write that ots:migrate-landlord needs is not on the
     * contract (see AuditLog).
     *
     * Three things are resolved here rather than by a caller, because a caller
     * that could choose them could get them wrong (AGENTS.md rule 17): the
     * operating-system account behind a console command, whether this process
     * is a console one at all, and the address a request came from. The IP is
     * read inside the closure, per entry, so one singleton serves every request
     * in a long-running worker.
     */
    private function registerAuditLog(): void
    {
        $this->app->singleton(AuditLog::class, static fn (Application $app): AuditLog => new AuditLog(
            new ActorResolver(
                OsUser::forThisMachine(),
                static fn (): bool => $app->runningInConsole(),
            ),
            static function () use ($app): ?string {
                // A console command comes from no address. Resolving the
                // request here would hand back a synthetic one and store a
                // placeholder that looks like an address.
                if ($app->runningInConsole()) {
                    return null;
                }

                return $app->make(Request::class)->ip();
            },
            static fn (): AuditEntry => new AuditEntry,
        ));

        $this->app->singleton(WritesAudit::class, static fn (Application $app): WritesAudit => $app->make(AuditLog::class));
    }

    /**
     * Bind the permission registry (Phase 2 deliverable 9, task T3).
     *
     * One singleton, reached through the PermissionRegistry contract so that a
     * module can register its own permissions from its service provider without
     * core being edited (MASTERPLAN Phase 6 deliverable 1).
     *
     * Bound in register() rather than boot(), because a module's own service
     * provider must be able to register during boot, and the registry seals
     * itself on the first read. Nothing here reads it.
     *
     * Core's own permissions are not registered from this file: the catalogue
     * constructs its own provider, which is how the reserved owner `core` is
     * enforced against a string a module could otherwise copy.
     *
     * `RoleGrants` (task T4) is bound here as well, and as a singleton on
     * purpose: it reports a dead grant — a stored permission the installed code
     * no longer offers — once per role and name rather than once per read, and
     * one instance is what makes that once per process. Binding it reads the
     * registry not at all; the registry seals on its first read, and
     * `RoleGrants` reads it only when a tenant's grant rows are being checked.
     */
    private function registerPermissions(): void
    {
        $this->app->singleton(PermissionCatalogue::class);

        $this->app->singleton(
            PermissionRegistry::class,
            static fn (Application $app): PermissionRegistry => $app->make(PermissionCatalogue::class),
        );

        $this->app->singleton(RoleGrants::class, static fn (Application $app): RoleGrants => new RoleGrants(
            $app->make(PermissionRegistry::class),
            // A role name never reaches a log line (task T4): the context the
            // closure is handed carries the role id and the sanitised
            // permission name, and RoleGrants reads nothing else.
            static function (string $message, array $context): void {
                Log::warning($message, $context);
            },
        ));
    }

    /**
     * Put the statement policy in front of every database connection.
     *
     * The protected tables are registered first, so that no connection is ever
     * guarded by a policy that does not yet know what it is guarding. The
     * landlord audit table is the only one in Phase 1; the per-tenant audit
     * table joins it in Phase 4.
     *
     * Both directions are needed. The event covers every connection resolved
     * from now on, including one re-established after a purge. The sweep covers
     * a connection another service provider resolved while the application was
     * still booting, whose event has already been dispatched. StatementGuard
     * ignores a connection it has already attached to, so the two cannot double
     * up.
     */
    private function guardStatements(): void
    {
        $this->app->make(StatementPolicy::class)->protect(
            StatementRule::appendOnly(AuditEntry::TABLE),
        );

        $guard = $this->app->make(StatementGuard::class);

        $this->app->make(Dispatcher::class)->listen(
            ConnectionEstablished::class,
            static function (ConnectionEstablished $event) use ($guard): void {
                $guard->attach($event->connection);
            },
        );

        $guard->attachToResolved($this->app->make(DatabaseManager::class));
    }

    private function registerCommands(): void
    {
        $this->commands([
            CreateTenantCommand::class,
            MigrateLandlordCommand::class,
            MigrateLandlordStatusCommand::class,
            MigrateLandlordRollbackCommand::class,
            MigrateTenantsCommand::class,
            MakeMigrationCommand::class,
            TenantOrphansCommand::class,
            TenantStatusCommand::class,
            SetTenantStateCommand::class,
            CreateIdentityCommand::class,
            AddIdentityMembershipCommand::class,
        ]);

        // Laravel's own database commands are replaced rather than hidden, so
        // that running one explains what to run instead. The replacement wins
        // because Artisan bootstrappers run in registration order and the last
        // command registered under a name is the one Artisan keeps; this
        // provider is registered through package discovery, after the
        // framework's own console provider.
        //
        // The replacement takes over the real command's own options, so that
        // `php artisan migrate --force` reaches the explanation instead of
        // failing on an unknown option: Symfony binds the input while it
        // resolves the command, which is before the command itself can choose
        // to ignore a validation error.
        $container = $this->app;

        Artisan::starting(static function (Artisan $artisan) use ($container): void {
            foreach (BlockedLaravelDatabaseCommand::blocked() as $name => $blocked) {
                $command = new BlockedLaravelDatabaseCommand($name, $blocked['reason'], $blocked['replacement']);

                $real = $container->make($blocked['command']);

                // An app is free to rebind one of these to something of its
                // own. If it has, the replacement keeps its own bare
                // definition rather than guessing.
                if ($real instanceof Command) {
                    $command->setDefinition($real->getNativeDefinition());
                }

                $artisan->resolve($command);
            }
        });
    }
}
