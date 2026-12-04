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
use Illuminate\Support\ServiceProvider;
use OpenTibbStack\Core\Console\BlockedLaravelDatabaseCommand;
use OpenTibbStack\Core\Console\MakeMigrationCommand;
use OpenTibbStack\Core\Console\MigrateLandlordCommand;
use OpenTibbStack\Core\Console\MigrateLandlordRollbackCommand;
use OpenTibbStack\Core\Console\MigrateLandlordStatusCommand;
use OpenTibbStack\Core\Database\StatementGuard;
use OpenTibbStack\Core\Database\StatementPolicy;
use OpenTibbStack\Core\Tenancy\TenancyServiceProvider;

/**
 * Service provider for the framework core package.
 *
 * Registered through Laravel package discovery, not through the skeleton's
 * bootstrap/providers.php, so an app that pulls in the package gets the core
 * wiring without editing its own bootstrap files.
 *
 * Encryption, audit and the developer layer bind here in later phases. Tenancy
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
     * Put the statement policy in front of every database connection.
     *
     * No protected table is registered yet: the audit tables arrive with the
     * audit log in task T-A2 and Phase 4. The guard is attached from here all
     * the same, so that a table becomes protected by one call to
     * StatementPolicy::protect() rather than by also remembering to wire the
     * connections up.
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
            MigrateLandlordCommand::class,
            MigrateLandlordStatusCommand::class,
            MigrateLandlordRollbackCommand::class,
            MakeMigrationCommand::class,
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
