<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Contracts\Console\Isolatable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Migrations\Migrator;
use OpenTibbStack\Core\Database\StatementPolicy;

/**
 * Runs the landlord migrations, and only those, on the landlord connection.
 *
 * Laravel's own migrate commands are disabled in OTS (see
 * BlockedLaravelDatabaseCommand) because they take the default connection and
 * the whole migrations directory, which in a one-database-per-tenant app is
 * the wrong thing by default.
 */
final class MigrateLandlordCommand extends Command implements Isolatable
{
    use ConfirmableTrait;

    protected $signature = 'ots:migrate-landlord
        {--force : Run without the production confirmation prompt}
        {--pretend : Print the SQL instead of running it}
        {--step : Record each migration in its own batch, so it can be rolled back on its own}';

    protected $description = 'Run the landlord migrations on the landlord connection';

    public function handle(Migrator $migrator, Application $app, StatementPolicy $policy): int
    {
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $path = LandlordMigrations::path($app);

        LandlordMigrations::using($migrator, $this->output, $policy, function () use ($migrator, $path): void {
            $migrator->run([$path], [
                'pretend' => $this->option('pretend'),
                'step' => $this->option('step'),
            ]);
        });

        return self::SUCCESS;
    }
}
