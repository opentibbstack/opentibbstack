<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Console;

use Illuminate\Console\Command;

/**
 * Creates a migration in the landlord folder or the tenant folder.
 *
 * Laravel's make:migration writes to database/migrations, which in OTS is the
 * one folder migrations must never sit in (AGENTS.md rule 23). Rather than
 * leave every developer to remember --path, this wrapper asks the only question
 * that matters — which side of the split the migration belongs to — and refuses
 * to guess.
 *
 * The architecture test tests/Architecture/MigrationFolderTest.php still fails
 * CI if a migration ends up in the root folder, so this command is convenience,
 * not the enforcement.
 */
final class MakeMigrationCommand extends Command
{
    protected $signature = 'ots:make-migration
        {name : The migration name, for example create_tenants_table}
        {--landlord : Create the migration in database/migrations/landlord}
        {--tenant : Create the migration in database/migrations/tenant}
        {--create= : The table the migration creates}
        {--table= : The table the migration changes}';

    protected $description = 'Create a migration in the landlord or tenant migration folder';

    public function handle(): int
    {
        $landlord = $this->option('landlord');
        $tenant = $this->option('tenant');

        if ($landlord === $tenant) {
            $this->components->error(
                'Pass exactly one of --landlord or --tenant. Landlord and tenant migrations are '
                .'separate folders and run on separate connections (AGENTS.md rule 23).'
            );

            return self::FAILURE;
        }

        $path = 'database/'.($landlord ? LandlordMigrations::PATH : 'migrations/tenant');

        $parameters = [
            'name' => $this->argument('name'),
            '--path' => $path,
        ];

        foreach (['create', 'table'] as $option) {
            $value = $this->option($option);

            if (is_string($value) && $value !== '') {
                $parameters['--'.$option] = $value;
            }
        }

        return $this->call('make:migration', $parameters);
    }
}
