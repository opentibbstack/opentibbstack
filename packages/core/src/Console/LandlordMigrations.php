<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Console;

use Illuminate\Console\OutputStyle;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Migrations\Migrator;

/**
 * Shared plumbing for the landlord migration commands.
 *
 * Migrations are split into a landlord folder and a tenant folder (AGENTS.md
 * rule 23), and each side runs on its own connection. This class is the one
 * place that pairs the two, so a command cannot accidentally point the landlord
 * path at a tenant connection or the other way round.
 *
 * The connection name is a constant rather than an argument: no caller gets to
 * choose it, which is the connection half of AGENTS.md rule 5.
 */
final class LandlordMigrations
{
    /**
     * The landlord connection name, as configured in config/database.php.
     */
    public const string CONNECTION = 'landlord';

    /**
     * The landlord migration folder, relative to the application's database
     * directory.
     */
    public const string PATH = 'migrations/landlord';

    public static function path(Application $app): string
    {
        return $app->databasePath(self::PATH);
    }

    /**
     * Run a migrator operation pinned to the landlord connection, with the
     * migration repository in place.
     *
     * usingConnection() restores whatever connection was in use afterwards, so
     * a command cannot leave the default connection pointing somewhere else.
     *
     * @param  callable(): void  $operation
     */
    public static function using(Migrator $migrator, OutputStyle $output, callable $operation): void
    {
        $migrator->setOutput($output);

        $migrator->usingConnection(self::CONNECTION, static function () use ($migrator, $operation): void {
            if (! $migrator->repositoryExists()) {
                $migrator->getRepository()->createRepository();
            }

            $operation();
        });
    }
}
