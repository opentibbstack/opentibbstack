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
 * Rolls the landlord migrations back, in development only.
 *
 * A rollback drops or alters live tables, and in production that is a data-loss
 * operation disguised as a convenience. There it is done by a reviewed forward
 * migration instead, which is also what AGENTS.md rule 23 implies: a released
 * migration is never edited, so the way back is a new migration, not an undo.
 *
 * The environment check is deliberately not overridable by a --force flag.
 */
final class MigrateLandlordRollbackCommand extends Command
{
    protected $signature = 'ots:migrate-landlord-rollback
        {--step=0 : Roll back this many migrations instead of the last batch}
        {--batch=0 : Roll back a specific batch number}
        {--pretend : Print the SQL instead of running it}';

    protected $description = 'Roll back landlord migrations (local and testing environments only)';

    public function handle(Migrator $migrator, Application $app, StatementPolicy $policy): int
    {
        if (! $app->environment(['local', 'testing'])) {
            $this->components->error(sprintf(
                'Refusing to roll back: the environment is [%s]. Roll back only in local or testing; '
                .'elsewhere, correct a released migration with a new forward migration (AGENTS.md rule 23).',
                $app->environment(),
            ));

            return self::FAILURE;
        }

        $path = LandlordMigrations::path($app);

        LandlordMigrations::using($migrator, $this->output, $policy, function () use ($migrator, $path): void {
            $migrator->rollback([$path], [
                'pretend' => $this->option('pretend'),
                'step' => (int) $this->option('step'),
                'batch' => (int) $this->option('batch'),
            ]);
        });

        return self::SUCCESS;
    }
}
