<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Console;

use Illuminate\Console\Command;
use OpenTibbStack\Core\Exceptions\SubdomainRefused;
use OpenTibbStack\Core\Exceptions\TenantCreationFailed;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use OpenTibbStack\Core\Tenancy\TenantNames;

/**
 * Creates one tenant (Phase 1 deliverable 4, task T6).
 *
 * The operator's way in to `CreateTenant`, which is where the work and the
 * ordering live. This file is about the conversation: what is asked for, what is
 * shown back, and what is never shown back.
 *
 * ## The practice name is prompted for, never passed as an argument
 *
 * `tenants.name` is classified `encrypted` (decision 0015), and a command-line
 * argument is written to the shell's history file and is visible in the process
 * list to every account on the machine. So the name is asked for interactively
 * and never echoed by this command afterwards: the confirmation line names the
 * tenant by `id` and `subdomain`.
 *
 * That makes the command refuse to run with `--no-interaction`, because there
 * would be no way to supply a name. The callers that use `CreateTenant` directly
 * are core itself and the test suite — the isolation harness in task T7 — and
 * `App\*` code cannot join them: `CreateTenant` is a core internal and is
 * unreachable from every `App` layer (decision 0014 section 4), and `Artisan`
 * cannot stand in for it either, because this command refuses a non-interactive
 * run. So creating a tenant from outside core means an interactive run of this
 * command, and where the Phase 5 platform-admin screen runs provisioning is an
 * open MASTERPLAN item.
 *
 * ## No tenant is left current
 *
 * Running the tenant migrations makes the tenant current. The `finally` here is
 * the outer guarantee that a process which ran this command does not carry on
 * with a tenant attached to it, whether the run succeeded, failed or threw
 * something nobody expected.
 */
final class CreateTenantCommand extends Command
{
    protected $signature = 'ots:create-tenant
        {subdomain : The subdomain the practice is reached at, under the central domain}';

    protected $description = 'Create a tenant: its database, its MySQL user, its schema and its tenant row';

    public function handle(CreateTenant $create): int
    {
        if (! $this->input->isInteractive()) {
            $this->error(
                'ots:create-tenant needs an interactive terminal: the practice name is prompted for rather '
                .'than passed as an argument, because an argument would be written to the shell history and '
                .'visible in the process list, and the name is treated as encrypted data (decision 0015). '
                .'Automation inside core, and the test suite, call OpenTibbStack\Core\Tenancy\CreateTenant '
                .'directly. App code cannot: it is a core internal and is unreachable from App (decision 0014 '
                .'section 4), so creating a tenant from outside core means running this command in an '
                .'interactive terminal.',
            );

            return self::FAILURE;
        }

        $subdomain = TenantNames::normaliseSubdomain($this->argument('subdomain'));

        // Shown back because it may differ from what was typed, and because it
        // is what every URL for this practice will hold. The subdomain is plain
        // (decision 0015); the name that follows is not, and is never printed.
        $this->line('Subdomain: '.$subdomain);

        $answer = $this->ask('Practice name');

        $name = is_string($answer) ? $answer : '';

        try {
            $tenant = $create->create($name, $subdomain, $this->output);
        } catch (SubdomainRefused $refusal) {
            $this->error($refusal->getMessage());

            return self::FAILURE;
        } catch (TenantCreationFailed $failure) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        } finally {
            // Belt and braces over the forget() inside TenantMigrations: a
            // process must never end a run with a tenant still current.
            Tenant::forgetCurrent();
        }

        $this->info(sprintf(
            'Tenant [%d] created and active at [%s], with database [%s] and MySQL user [%s].',
            $tenant->id,
            $tenant->subdomain,
            $tenant->database,
            $tenant->db_username,
        ));

        return self::SUCCESS;
    }
}
