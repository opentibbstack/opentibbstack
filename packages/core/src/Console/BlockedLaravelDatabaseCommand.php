<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Console\DumpCommand;
use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Database\Console\Migrations\InstallCommand;
use Illuminate\Database\Console\Migrations\MigrateCommand;
use Illuminate\Database\Console\Migrations\RefreshCommand;
use Illuminate\Database\Console\Migrations\ResetCommand;
use Illuminate\Database\Console\Migrations\RollbackCommand;
use Illuminate\Database\Console\Migrations\StatusCommand;
use Illuminate\Database\Console\WipeCommand;

/**
 * Shadows the Laravel database commands that are wrong by default in OTS, so
 * that running one explains itself instead of doing damage.
 *
 * Two kinds of command are shadowed here.
 *
 * The migrate commands default to the default connection and the whole
 * database/migrations directory. In an app with one database per tenant
 * (decision 0003) and migrations split per side (AGENTS.md rule 23) that
 * default is wrong in a way that is hard to notice: `php artisan migrate` would
 * run nothing at all now, and after the first tenant migration lands it would
 * try to run tenant tables into the landlord database.
 *
 * db:wipe and schema:dump are shadowed for a different reason. db:wipe drops
 * every table on a connection, which includes the audit log that rule 20 says
 * is append-only; dropping it is the one deletion the statement policy cannot
 * read as a deletion, because it is spelled DROP. schema:dump writes a squashed
 * schema file that later runs in place of the migrations, which skips the
 * landlord and tenant split and the migration history with it.
 *
 * Each name is replaced by an instance of this command, registered under the
 * same name, which explains what to run instead and exits non-zero. One class
 * covers every name: the name, the reason and the replacement are constructor
 * arguments.
 *
 * A developer types the flags out of habit — `php artisan migrate --force` —
 * and that has to reach the explanation rather than a Symfony "option does not
 * exist" error. ignoreValidationErrors() is not enough on its own: Symfony
 * binds the input in Application::resolveCommandTree(), before Command::run()
 * gets a chance to ignore anything. So the service provider copies the real
 * command's own option definition onto the replacement, and this command keeps
 * ignoreValidationErrors() for anything that copy misses.
 */
final class BlockedLaravelDatabaseCommand extends Command
{
    public function __construct(
        string $name,
        private readonly string $reason,
        private readonly ?string $replacement,
    ) {
        $this->signature = $name;
        $this->description = $replacement === null
            ? 'Disabled in OTS'
            : 'Disabled in OTS — use '.$replacement;

        parent::__construct();

        $this->ignoreValidationErrors();
    }

    /**
     * The Laravel database commands OTS disables: the class that implements
     * each one, why it is disabled, and what to run instead where there is
     * something to run.
     *
     * The class is listed so the replacement can take over that command's own
     * options. Laravel registers these through a deferred service provider, so
     * they are not in the Artisan registry when this package wires itself up —
     * the container is asked for them instead, which registers that provider.
     *
     * @return array<string, array{command: class-string<Command>, reason: string, replacement: string|null}>
     */
    public static function blocked(): array
    {
        $splitSides = 'Migrations are split into a landlord folder and a tenant folder and each side runs on '
            .'its own connection (AGENTS.md rule 23).';

        return [
            'migrate' => [
                'command' => MigrateCommand::class,
                'reason' => $splitSides,
                'replacement' => 'ots:migrate-landlord, or ots:migrate-tenants for tenant databases',
            ],
            'migrate:install' => [
                'command' => InstallCommand::class,
                'reason' => $splitSides,
                'replacement' => 'ots:migrate-landlord, which creates the migration repository itself',
            ],
            'migrate:status' => [
                'command' => StatusCommand::class,
                'reason' => $splitSides,
                'replacement' => 'ots:migrate-landlord-status',
            ],
            'migrate:rollback' => [
                'command' => RollbackCommand::class,
                'reason' => $splitSides,
                'replacement' => 'ots:migrate-landlord-rollback (local and testing only)',
            ],
            'migrate:reset' => [
                'command' => ResetCommand::class,
                'reason' => $splitSides,
                'replacement' => 'ots:migrate-landlord-rollback (local and testing only)',
            ],
            'migrate:refresh' => [
                'command' => RefreshCommand::class,
                'reason' => $splitSides,
                'replacement' => 'ots:migrate-landlord-rollback followed by ots:migrate-landlord',
            ],
            'migrate:fresh' => [
                'command' => FreshCommand::class,
                'reason' => $splitSides,
                'replacement' => 'ots:migrate-landlord-rollback followed by ots:migrate-landlord',
            ],
            'db:wipe' => [
                'command' => WipeCommand::class,
                'reason' => 'Dropping every table on a connection takes the append-only audit log with it '
                    .'(AGENTS.md rule 20), and on a tenant connection it would do that to a practice\'s '
                    .'patient records.',
                'replacement' => 'ots:migrate-landlord-rollback followed by ots:migrate-landlord, in local '
                    .'and testing only',
            ],
            'schema:dump' => [
                'command' => DumpCommand::class,
                'reason' => 'A squashed schema runs in place of the migrations, which loses the landlord and '
                    .'tenant split and the migration history that AGENTS.md rule 23 depends on.',
                'replacement' => null,
            ],
        ];
    }

    public function handle(): int
    {
        $this->components->error(sprintf(
            '[%s] is disabled in OTS. %s%s',
            $this->getName() ?? '',
            $this->reason,
            $this->replacement === null ? '' : ' Run '.$this->replacement.' instead.',
        ));

        return self::FAILURE;
    }
}
