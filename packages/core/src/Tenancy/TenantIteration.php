<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use Closure;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Spatie\Multitenancy\TenantCollection;
use Throwable;

/**
 * Run a piece of work for each of several tenants, safely (Phase 1
 * deliverable 6, task T9).
 *
 * This is the "helper to run code for each tenant" of MASTERPLAN Phase 1
 * deliverable 6, and the thing decision 0003 means by "Reports across tenants
 * are not possible with one query. They need the tenant-iteration helper".
 * {@see TenantSelection} decides *which* tenants; this runs the work for them.
 *
 * ## Each tenant is made current, and forgotten even when the work throws
 *
 * The make-current, forget and restore mechanics are spatie's
 * `IsTenant::execute()`, which remembers what was current, makes this tenant
 * current, runs the callable and restores or forgets in a `finally`. Reusing it
 * rather than writing another one means there is one implementation of the one
 * thing that must not be got wrong. On top of that, {@see each()} forgets around
 * the whole run in its own `finally`, so a process that ran an iteration does not
 * carry on with a tenant attached to it — the same belt-and-braces
 * `ots:migrate-tenants` already uses, and the reason it uses it is the defect
 * task T9 fixed in `ResolveTenant`.
 *
 * ## One tenant failing does not stop the others
 *
 * A `Throwable` from the work is caught, `report()`ed and recorded as a
 * {@see TenantIterationResult}; the run carries on. One practice's broken job
 * must not leave every other practice behind code that is already deployed.
 * `$stopOnFailure` is the other behaviour, for work that is not trusted yet.
 *
 * Nothing is repaired and nothing is retried. A re-run is the recovery, which is
 * only true if the work itself is safe to run twice — that is the caller's
 * contract, not this class's.
 *
 * ## No landlord cursor is held open
 *
 * Ids in, one `find()` per tenant inside the loop. A cursor held open across the
 * work would keep a landlord connection busy for as long as the slowest tenant
 * takes, which is why spatie's `Commands\Concerns\TenantAware` — which selects
 * with `->cursor()` — is not used here. Tenants number in the hundreds (decision
 * 0015), so one query each costs nothing worth optimising, and the landlord
 * connection stays free for the work itself to use.
 *
 * Internal (decision 0014 section 3). Publishing it as versioned surface, so
 * modules can obey `AGENTS.md` rule 7, is a MASTERPLAN open item for Phase 6,
 * alongside publishing the isolation harness.
 */
final class TenantIteration
{
    /**
     * Run $work for each tenant id, in the order given.
     *
     * @param  list<int>  $ids  From {@see TenantSelection::select()}.
     * @param  Closure(Tenant): void  $work  Called with the tenant current.
     * @return list<TenantIterationResult>
     */
    public function each(Tenant $prototype, array $ids, Closure $work, bool $stopOnFailure = false): array
    {
        $results = [];

        try {
            foreach ($ids as $id) {
                $tenant = $prototype->newQuery()->find($id);

                if (! $tenant instanceof Tenant) {
                    $results[] = new TenantIterationResult(
                        id: $id,
                        subdomain: '',
                        outcome: TenantIterationResult::OUTCOME_GONE,
                    );

                    continue;
                }

                $results[] = $result = $this->one($tenant, $work);

                if ($result->failed() && $stopOnFailure) {
                    break;
                }
            }
        } finally {
            // The outer guarantee, on top of the one inside execute(). A tenant
            // must never survive an iteration run.
            Tenant::forgetCurrent();
        }

        return $results;
    }

    /**
     * Run $work for every tenant in a collection that is already loaded.
     *
     * For a caller that holds a `TenantCollection` — anything an Eloquent query
     * on the tenant model returns, since `Tenant::newCollection()` returns that
     * class — and does not want a second query per tenant. It hands off to
     * spatie's `eachCurrent()`, which maps `execute()` over the collection, and
     * it has the same failure handling as {@see each()}.
     *
     * The trade against {@see each()} is memory rather than safety: the whole
     * collection is already in memory, so there is no cursor here either.
     *
     * @param  TenantCollection<int, Tenant>  $tenants
     * @param  Closure(Tenant): void  $work
     * @return list<TenantIterationResult>
     */
    public function eachOf(TenantCollection $tenants, Closure $work): array
    {
        $results = [];

        try {
            // eachCurrent() is what makes each tenant current, through
            // execute(); the try sits *inside* the callable so a throw is
            // recorded here rather than ending the loop.
            $tenants->eachCurrent(function (Tenant $tenant) use ($work, &$results): void {
                /** @var list<TenantIterationResult> $results */
                $results[] = $this->outcomeOf($tenant, $work);
            });
        } finally {
            Tenant::forgetCurrent();
        }

        return $results;
    }

    /**
     * Make one tenant current through spatie's `execute()` and run the work.
     *
     * `execute()` remembers what was current, makes this tenant current, runs
     * the callable and restores or forgets in a `finally` — which is the
     * "forgotten even when the work throws" guarantee, and the reason this does
     * not roll its own. Its return type is `mixed`, so the outcome comes back by
     * reference rather than through it.
     *
     * @param  Closure(Tenant): void  $work
     */
    private function one(Tenant $tenant, Closure $work): TenantIterationResult
    {
        $outcome = null;

        $tenant->execute(function (Tenant $current) use ($work, &$outcome): void {
            $outcome = $this->outcomeOf($current, $work);
        });

        if (! $outcome instanceof TenantIterationResult) {
            // Only reachable if execute() stopped calling its callable, which
            // would mean the work never ran for this tenant. Reported as a
            // failure rather than as a success, because a silent skip is the one
            // outcome a per-tenant run must never produce.
            return new TenantIterationResult(
                id: $tenant->id,
                subdomain: $tenant->subdomain,
                outcome: TenantIterationResult::OUTCOME_FAILED,
                failure: self::class.'::one did not run the work',
            );
        }

        return $outcome;
    }

    /**
     * Run $work for one tenant, with that tenant already current, and say what
     * happened.
     *
     * @param  Closure(Tenant): void  $work
     */
    private function outcomeOf(Tenant $tenant, Closure $work): TenantIterationResult
    {
        try {
            $work($tenant);
        } catch (Throwable $exception) {
            // Reported, never rendered: a QueryException carries the statement
            // and its bindings (AGENTS.md rules 11 and 12). The result keeps the
            // exception's class name and nothing from its message.
            report($exception);

            return new TenantIterationResult(
                id: $tenant->id,
                subdomain: $tenant->subdomain,
                outcome: TenantIterationResult::OUTCOME_FAILED,
                failure: $exception::class,
            );
        }

        return new TenantIterationResult(
            id: $tenant->id,
            subdomain: $tenant->subdomain,
            outcome: TenantIterationResult::OUTCOME_DONE,
        );
    }
}
