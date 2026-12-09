<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Models\Landlord\Tenant;

/**
 * Which tenants a run covers (Phase 1 task T3a, extracted in task T9).
 *
 * This is `ots:migrate-tenants`'s selection logic, lifted out unchanged so that
 * command and every per-tenant scheduled command share one selector rather than
 * growing a second one. `MigrateTenantsCommand`'s own docblock promised this:
 * "task T9 owns the tenant-iteration helper, and publishing one now would
 * publish a contract T9 has to change … When T9 lands it replaces
 * `selectedTenantIds()`".
 *
 * ## Which tenants, by state
 *
 * Default: every state that permits background work, which is
 * {@see TenantWorkStates::permitted()} and nothing else. The list is **not**
 * repeated here. `suspended` and `exited` are opt-in with `--state`, never
 * refused, because naming a state is an operator saying they mean it.
 *
 * ## Naming a tenant overrides its state
 *
 * `--tenant` selects that tenant **whatever its state**, because naming one
 * tenant is explicit intent. Only `id` and `subdomain` match — the same two
 * fields `multitenancy.tenant_artisan_search_fields` allows, for the reason that
 * file gives: every other column is a credential, infrastructure, or a status
 * word that would select many tenants at once. `name` is never matched and never
 * printed (decision 0015).
 *
 * A `--tenant` value that matches nothing refuses the whole run rather than
 * being skipped quietly: an operator who named a tenant meant that tenant, and a
 * typo in a subdomain must not look like a successful run.
 *
 * ## Ids, not models, and no cursor
 *
 * One query returning ids, which the caller then loads one tenant at a time. A
 * cursor held open across the work would keep a landlord connection busy for as
 * long as the slowest tenant takes. Tenants number in the hundreds (decision
 * 0015), so loading each one on its own afterwards costs nothing worth
 * optimising. This is also why spatie's `Commands\Concerns\TenantAware` is not
 * used: it selects with `->cursor()`, cannot express a state filter, and treats a
 * `--tenant` value that matched nothing as a warning with a success exit code.
 *
 * ## It decides, it never prints
 *
 * Messages are returned, not written to an output, so the selector is testable
 * without a command and so both callers print the same words. `refusal` being
 * non-null is the only failure signal; `ids` is then empty and must not be used.
 *
 * Internal (decision 0014 section 3).
 */
final class TenantSelection
{
    /**
     * The states a run covers when nothing is asked for.
     *
     * Derived from {@see TenantWorkStates}, so the states a scheduled run covers
     * and the states a queued job is allowed in are one statement read twice.
     *
     * @return list<TenantState>
     */
    public static function defaultStates(): array
    {
        return TenantWorkStates::permitted();
    }

    /**
     * Resolve `--tenant` and `--state` values to a list of tenant ids.
     *
     * @param  list<string>  $named  The `--tenant` values. Non-empty wins over $stateValues.
     * @param  list<string>  $stateValues  The `--state` values. Empty means {@see defaultStates()}.
     * @param  string  $nothingDone  The caller's own last sentence for a refusal, for example
     *                               "Nothing was migrated." The selector does not know what the
     *                               caller was about to do, and `ots:migrate-tenants` shipped
     *                               its wording in task T3a.
     * @return array{ids: list<int>, info: string|null, refusal: string|null}
     */
    public function select(Tenant $prototype, array $named, array $stateValues, string $nothingDone): array
    {
        if ($named !== []) {
            return $this->idsForNamed($prototype, $named, $nothingDone);
        }

        $states = $this->states($stateValues);

        if ($states === null) {
            return [
                'ids' => [],
                'info' => null,
                'refusal' => sprintf(
                    'There is no tenant state [%s]. The states are: %s (decision 0008). %s',
                    $this->firstUnknownState($stateValues),
                    implode(', ', array_map(
                        static fn (TenantState $known): string => $known->value,
                        TenantState::cases(),
                    )),
                    $nothingDone,
                ),
            ];
        }

        /** @var list<int> $ids */
        $ids = $prototype->newQuery()
            ->where(static function (Builder $query) use ($states): void {
                foreach ($states as $index => $state) {
                    $index === 0
                        ? $query->where('state', $state->value)
                        : $query->orWhere('state', $state->value);
                }
            })
            ->pluck('id')
            ->all();

        // Sorted here rather than in SQL. Ids are the primary key, so this is
        // the same order either way, and the landlord query stays to the
        // builder methods the architecture checks allow.
        sort($ids);

        return [
            'ids' => $ids,
            'info' => sprintf(
                'Selected %d tenant(s) in state(s): %s.',
                count($ids),
                implode(', ', array_map(static fn (TenantState $state): string => $state->value, $states)),
            ),
            'refusal' => null,
        ];
    }

    /**
     * Resolve each `--tenant` value to one tenant id, by id or by subdomain.
     *
     * @param  list<string>  $named
     * @return array{ids: list<int>, info: string|null, refusal: string|null}
     */
    private function idsForNamed(Tenant $prototype, array $named, string $nothingDone): array
    {
        $ids = [];

        foreach ($named as $value) {
            $tenant = $prototype->newQuery()
                ->where(static function (Builder $query) use ($value): void {
                    $query->where('subdomain', $value);

                    // Only when the value could be an id at all. A subdomain is
                    // never all digits — SubdomainRules requires a letter first
                    // — so the two fields cannot both match one value.
                    if (ctype_digit($value)) {
                        $query->orWhere('id', (int) $value);
                    }
                })
                ->first();

            if (! $tenant instanceof Tenant) {
                return [
                    'ids' => [],
                    'info' => null,
                    'refusal' => sprintf(
                        'No tenant matches [%s]. A tenant is named by its id or its subdomain, and by nothing '
                        .'else (decision 0015). %s',
                        $value,
                        $nothingDone,
                    ),
                ];
            }

            if (! in_array($tenant->id, $ids, true)) {
                $ids[] = $tenant->id;
            }
        }

        sort($ids);

        return [
            'ids' => $ids,
            'info' => sprintf('Selected %d named tenant(s), whatever their state.', count($ids)),
            'refusal' => null,
        ];
    }

    /**
     * The states a run covers, or null when a value is not one of the four.
     *
     * @param  list<string>  $values
     * @return list<TenantState>|null
     */
    private function states(array $values): ?array
    {
        if ($values === []) {
            return self::defaultStates();
        }

        $states = [];

        foreach ($values as $value) {
            $state = TenantState::tryFrom($value);

            if ($state === null) {
                return null;
            }

            if (! in_array($state, $states, true)) {
                $states[] = $state;
            }
        }

        return $states;
    }

    /**
     * The first `--state` value that is not one of the four, for the refusal.
     *
     * @param  list<string>  $values
     */
    private function firstUnknownState(array $values): string
    {
        foreach ($values as $value) {
            if (TenantState::tryFrom($value) === null) {
                return $value;
            }
        }

        // Unreachable: this is only asked after states() returned null, which it
        // does only when one of the values is unknown.
        return '';
    }
}
