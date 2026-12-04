<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Migrations\Migrator;
use OpenTibbStack\Core\Database\StatementPolicy;

/**
 * Shows which landlord migrations have run and which are pending.
 *
 * Read-only, so it is not restricted to development environments: an operator
 * on a production app server needs to see migration state without being able
 * to change it.
 */
final class MigrateLandlordStatusCommand extends Command
{
    protected $signature = 'ots:migrate-landlord-status';

    protected $description = 'Show the status of the landlord migrations';

    public function handle(Migrator $migrator, Application $app, StatementPolicy $policy): int
    {
        $path = LandlordMigrations::path($app);

        /** @var list<array{string, string, string}> $rows */
        $rows = [];

        LandlordMigrations::using($migrator, $this->output, $policy, function () use ($migrator, $path, &$rows): void {
            $batches = $migrator->getRepository()->getMigrationBatches();

            foreach (array_keys($migrator->getMigrationFiles([$path])) as $name) {
                $batch = $batches[$name] ?? null;

                $rows[] = $batch === null
                    ? [$name, 'Pending', '-']
                    : [$name, 'Ran', (string) $batch];
            }
        });

        if ($rows === []) {
            $this->components->warn('No landlord migrations found in '.LandlordMigrations::PATH.'.');

            return self::SUCCESS;
        }

        $this->table(['Migration', 'Status', 'Batch'], $rows);

        return self::SUCCESS;
    }
}
