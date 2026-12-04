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
use OpenTibbStack\Core\Database\BypassKey;
use OpenTibbStack\Core\Database\StatementPolicy;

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
 *
 * It is also one of the two places in the repository allowed to hold a
 * StatementPolicy bypass key. A migration that creates, alters or drops a
 * protected table names that table, and the statement policy refuses anything
 * but a plain SELECT or INSERT on one. The landlord-migrations purpose widens
 * that to the schema verbs for the duration of the migration run and no
 * further: under it, UPDATE, DELETE, REPLACE and TRUNCATE on a protected table
 * are still refused.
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
     * migration repository in place, under the landlord-migrations statement
     * policy purpose.
     *
     * usingConnection() restores whatever connection was in use afterwards, so
     * a command cannot leave the default connection pointing somewhere else.
     * bypass() restores the previous purpose the same way, including when the
     * migration throws.
     *
     * Whatever the operation returns is handed back, so a caller can act on the
     * result of its own run — ots:migrate-landlord audits how many migrations
     * ran — without reading the migration repository a second time and getting
     * a different answer.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $operation
     * @return TReturn
     */
    public static function using(
        Migrator $migrator,
        OutputStyle $output,
        StatementPolicy $policy,
        callable $operation,
<<<<<<< HEAD
    ): mixed {
        $migrator->setOutput($output);

        return $policy->bypass(BypassKey::forLandlordMigrations(), static function () use ($migrator, $operation): mixed {
            return $migrator->usingConnection(self::CONNECTION, static function () use ($migrator, $operation): mixed {
=======
    ): void {
        $migrator->setOutput($output);

        $policy->bypass(BypassKey::forLandlordMigrations(), static function () use ($migrator, $operation): void {
            $migrator->usingConnection(self::CONNECTION, static function () use ($migrator, $operation): void {
>>>>>>> origin/main
                if (! $migrator->repositoryExists()) {
                    $migrator->getRepository()->createRepository();
                }

<<<<<<< HEAD
                return $operation();
=======
                $operation();
>>>>>>> origin/main
            });
        });
    }
}
