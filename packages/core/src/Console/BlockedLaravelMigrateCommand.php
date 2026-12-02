<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Database\Console\Migrations\InstallCommand;
use Illuminate\Database\Console\Migrations\MigrateCommand;
use Illuminate\Database\Console\Migrations\RefreshCommand;
use Illuminate\Database\Console\Migrations\ResetCommand;
use Illuminate\Database\Console\Migrations\RollbackCommand;
use Illuminate\Database\Console\Migrations\StatusCommand;

/**
 * Shadows Laravel's migrate commands so they cannot be run in OTS.
 *
 * Laravel's migrate commands default to the default connection and the whole
 * database/migrations directory. In an app with one database per tenant
 * (decision 0003) and migrations split per side (AGENTS.md rule 23) that
 * default is wrong in a way that is hard to notice: `php artisan migrate` would
 * run nothing at all now, and after the first tenant migration lands it would
 * try to run tenant tables into the landlord database.
 *
 * So each one is replaced by an instance of this command, registered under the
 * same name, which explains what to run instead and exits non-zero. One class
 * covers every name: the name and the replacement are constructor arguments.
 *
 * A developer types the flags out of habit — `php artisan migrate --force` —
 * and that has to reach the explanation rather than a Symfony "option does not
 * exist" error. ignoreValidationErrors() is not enough on its own: Symfony
 * binds the input in Application::resolveCommandTree(), before Command::run()
 * gets a chance to ignore anything. So the service provider copies the real
 * command's own option definition onto the replacement, and this command keeps
 * ignoreValidationErrors() for anything that copy misses.
 */
final class BlockedLaravelMigrateCommand extends Command
{
    public function __construct(string $name, private readonly string $replacement)
    {
        $this->signature = $name;
        $this->description = 'Disabled in OTS — use '.$replacement;

        parent::__construct();

        $this->ignoreValidationErrors();
    }

    /**
     * Laravel's migrate commands: the class that implements each one, and what
     * to run instead.
     *
     * The class is listed so the replacement can take over that command's own
     * options. Laravel registers these through a deferred service provider, so
     * they are not in the Artisan registry when this package wires itself up —
     * the container is asked for them instead, which registers that provider.
     *
     * @return array<string, array{command: class-string<Command>, replacement: string}>
     */
    public static function blocked(): array
    {
        return [
            'migrate' => [
                'command' => MigrateCommand::class,
                'replacement' => 'ots:migrate-landlord, or ots:migrate-tenants for tenant databases',
            ],
            'migrate:install' => [
                'command' => InstallCommand::class,
                'replacement' => 'ots:migrate-landlord, which creates the migration repository itself',
            ],
            'migrate:status' => [
                'command' => StatusCommand::class,
                'replacement' => 'ots:migrate-landlord-status',
            ],
            'migrate:rollback' => [
                'command' => RollbackCommand::class,
                'replacement' => 'ots:migrate-landlord-rollback (local and testing only)',
            ],
            'migrate:reset' => [
                'command' => ResetCommand::class,
                'replacement' => 'ots:migrate-landlord-rollback (local and testing only)',
            ],
            'migrate:refresh' => [
                'command' => RefreshCommand::class,
                'replacement' => 'ots:migrate-landlord-rollback followed by ots:migrate-landlord',
            ],
            'migrate:fresh' => [
                'command' => FreshCommand::class,
                'replacement' => 'ots:migrate-landlord-rollback followed by ots:migrate-landlord',
            ],
        ];
    }

    public function handle(): int
    {
        $this->components->error(sprintf(
            '[%s] is disabled in OTS. Migrations are split into a landlord folder and a tenant folder '
            .'and each side runs on its own connection (AGENTS.md rule 23). Run %s instead.',
            $this->getName() ?? '',
            $this->replacement,
        ));

        return self::FAILURE;
    }
}
