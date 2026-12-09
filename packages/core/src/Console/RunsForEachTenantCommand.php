<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Console;

use Closure;
use Illuminate\Console\Command;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantIteration;
use OpenTibbStack\Core\Tenancy\TenantIterationResult;
use OpenTibbStack\Core\Tenancy\TenantSelection;
use Spatie\Multitenancy\Contracts\IsTenant;

/**
 * The base class for a command that does its work once per tenant (Phase 1
 * deliverable 6, task T9).
 *
 * This is how a scheduled per-tenant command is written in OTS. Extend it,
 * declare the three options below in the signature, and put the work in a
 * closure handed to {@see runForEachTenant()}; selection, iteration, the report,
 * the exit code and forgetting the tenant are all handled here.
 *
 * ```php
 * final class ExampleCommand extends RunsForEachTenantCommand
 * {
 *     protected $signature = 'ots:example
 *         {--tenant=* : One tenant, by id or subdomain. Repeatable. Selects that tenant whatever its state}
 *         {--state=* : Run on these states instead of the default}
 *         {--stop-on-failure : Stop at the first tenant that fails instead of continuing}';
 *
 *     public function handle(): int
 *     {
 *         return $this->runForEachTenant(function (Tenant $tenant): void {
 *             // Runs with $tenant current. Every Cache::, Session:: and tenant
 *             // connection call in here is that tenant's.
 *         });
 *     }
 * }
 * ```
 *
 * ## An abstract class rather than a trait
 *
 * It began as a trait, which is the more usual shape for something a `Command`
 * mixes in. A trait that nothing in core uses cannot be analysed — PHPStan at
 * level max reports `trait.unused` and skips it — and that report is fair rather
 * than noise: core ships no per-tenant command of its own yet, so a trait here
 * would be a published shape with no consumer and no analysis. As a base class
 * it is analysed as written, and the first core command that needs it extends it.
 *
 * ## What it gives you, and why each piece is not the command's business
 *
 *  - **Selection by state and by name** is {@see TenantSelection}, the same
 *    selector `ots:migrate-tenants` uses, so there is one answer to "which
 *    tenants" on the platform. Its default is every state that permits
 *    background work — `TenantWorkStates`, which is also what the queue gate
 *    enforces, so a scheduled run and a queued job cannot disagree about a
 *    state.
 *  - **Iteration** is {@see TenantIteration}: each tenant made current through
 *    spatie's `execute()`, forgotten even when the work throws, one failure
 *    never stopping the rest, and no landlord cursor held open across the work.
 *  - **The report** names a tenant by `id` and `subdomain` only. Never the
 *    practice name (decision 0015), never the database name, the MySQL account
 *    or the driver's message (`AGENTS.md` rules 11 and 12) — the failing
 *    exception's class name is as much as is printed, and the message itself goes
 *    to the application log through `report()`.
 *  - **The exit code** is non-zero if any tenant failed, so a scheduler notices.
 *
 * Spatie's own `Commands\Concerns\TenantAware` is deliberately not used; the
 * reasons are in {@see TenantSelection} and {@see TenantIteration}.
 *
 * Internal (decision 0014 section 3). Publishing the tenant-iteration surface,
 * so a module can obey `AGENTS.md` rule 7, is a MASTERPLAN open item for
 * Phase 6.
 */
abstract class RunsForEachTenantCommand extends Command
{
    /**
     * Run $work once for each selected tenant, print the report, return the
     * exit code.
     *
     * @param  Closure(Tenant): void  $work  Called with the tenant current.
     */
    protected function runForEachTenant(Closure $work): int
    {
        // The configured tenant model, so an application that subclasses it gets
        // its own. There is no second check that it is the OTS model here, the
        // way `ots:migrate-tenants` has one: that command is handed an
        // `IsTenant` as a method parameter, which could be anything, while this
        // reads the container binding that `TenancyServiceProvider::boot()`
        // refuses to boot without — it rejects any `multitenancy.tenant_model`
        // that is not this model or a subclass of it, and
        // `skeleton/tests/Feature/TenancyServiceProviderTest.php` proves it. One
        // wall, in the place that can actually hold it.
        $prototype = app(IsTenant::class);

        $selection = app(TenantSelection::class)->select(
            $prototype,
            $this->tenantOptionValues('tenant'),
            $this->tenantOptionValues('state'),
            'Nothing was done.',
        );

        if ($selection['refusal'] !== null) {
            $this->components->error($selection['refusal']);

            return self::FAILURE;
        }

        if ($selection['info'] !== null) {
            $this->components->info($selection['info']);
        }

        if ($selection['ids'] === []) {
            $this->components->info('No tenant matched, so nothing was done.');

            return self::SUCCESS;
        }

        $results = app(TenantIteration::class)->each(
            $prototype,
            $selection['ids'],
            $work,
            $this->option('stop-on-failure') === true,
        );

        return $this->reportTenantRun($results);
    }

    /**
     * Print one row per tenant and return the exit code.
     *
     * @param  list<TenantIterationResult>  $results
     */
    protected function reportTenantRun(array $results): int
    {
        /** @var list<array{0: string, 1: string, 2: string, 3: string}> $rows */
        $rows = [];

        $failed = false;

        foreach ($results as $result) {
            $rows[] = [
                (string) $result->id,
                $result->subdomain,
                $result->outcome,
                $result->failure ?? '',
            ];

            if ($result->failed()) {
                $failed = true;
            }
        }

        $this->table(['Tenant', 'Subdomain', 'Outcome', 'Failure'], $rows);

        if ($failed) {
            $this->components->error(
                'At least one tenant failed. The others still had their turn. See the application log.',
            );
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * One repeatable option's values, as strings.
     *
     * A value that is not a string at all is passed through as its type name, so
     * the selector refuses it and names it rather than this method dropping it
     * and widening the run.
     *
     * @return list<string>
     */
    private function tenantOptionValues(string $name): array
    {
        $option = $this->option($name);

        if (! is_array($option)) {
            return [];
        }

        $values = [];

        foreach ($option as $value) {
            if ($value === '') {
                continue;
            }

            $values[] = is_string($value) ? $value : get_debug_type($value);
        }

        return $values;
    }
}
