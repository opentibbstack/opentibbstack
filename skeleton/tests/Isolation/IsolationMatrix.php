<?php

declare(strict_types=1);

namespace Tests\Isolation;

use OpenTibbStack\Core\Models\Landlord\Tenant;
use Throwable;

/**
 * Runs every registered isolation case against every tenant, and reports every
 * failure rather than the first (Phase 1 deliverable 9, task T7).
 *
 * The matrix, not the case, decides what isolation means. Three questions, the
 * same for every surface:
 *
 *  1. **Own data is there.** Each tenant reads back its own marker. Without
 *     this a surface that stores nothing at all, or refuses every read, would
 *     pass the next question for the wrong reason.
 *  2. **No other tenant's data is there.** Each tenant reads none of the other
 *     tenants' markers. This is the Phase 1 acceptance check: "A request on
 *     tenant A's subdomain can never read tenant B's rows, cache entries,
 *     session, queued job data or files."
 *  3. **Nothing is there with no tenant current.** After the last tenant is
 *     forgotten, the read is either refused or sees no marker at all. A
 *     resource that keeps answering with the last tenant's data once the tenant
 *     is gone is how a queue worker, a console command or a request on the
 *     central host reaches the wrong practice.
 *
 * Failures are collected, not thrown, so one run names every broken surface.
 * A matrix that stopped at the first failure would hide the other four behind
 * whichever one happened to be registered first.
 */
final class IsolationMatrix
{
    /**
     * Run the whole matrix and return one line per failure. An empty list is a
     * pass.
     *
     * @param  list<Tenant>  $tenants
     * @param  list<IsolationCase>  $cases
     * @return list<string>
     */
    public static function run(array $tenants, array $cases): array
    {
        $markers = [];

        foreach ($tenants as $tenant) {
            $markers[(int) $tenant->getKey()] = IsolationProbe::marker($tenant);
        }

        $failures = self::write($tenants, $cases, $markers);

        // A write that failed leaves nothing to read, and the read assertions
        // would then report a second, misleading failure for the same cause.
        if ($failures !== []) {
            Tenant::forgetCurrent();

            return $failures;
        }

        $failures = self::read($tenants, $cases, $markers);

        Tenant::forgetCurrent();

        return array_values(array_merge($failures, self::readWithNoTenant($cases, $markers)));
    }

    /**
     * Question 0: every case can prepare itself and write one marker per
     * tenant.
     *
     * @param  list<Tenant>  $tenants
     * @param  list<IsolationCase>  $cases
     * @param  array<int, string>  $markers
     * @return list<string>
     */
    private static function write(array $tenants, array $cases, array $markers): array
    {
        $failures = [];

        foreach ($tenants as $tenant) {
            $tenant->makeCurrent();

            foreach ($cases as $case) {
                try {
                    $case->prepare($tenant);
                    $case->write($tenant, $markers[(int) $tenant->getKey()]);
                } catch (Throwable $exception) {
                    $failures[] = sprintf(
                        '%s: writing for tenant %d failed: %s',
                        self::describe($case),
                        (int) $tenant->getKey(),
                        $exception->getMessage(),
                    );
                }
            }
        }

        return $failures;
    }

    /**
     * Questions 1 and 2: own marker present, every other tenant's marker
     * absent.
     *
     * @param  list<Tenant>  $tenants
     * @param  list<IsolationCase>  $cases
     * @param  array<int, string>  $markers
     * @return list<string>
     */
    private static function read(array $tenants, array $cases, array $markers): array
    {
        $failures = [];

        foreach ($tenants as $tenant) {
            $tenant->makeCurrent();

            $id = (int) $tenant->getKey();
            $own = $markers[$id];

            foreach ($cases as $case) {
                try {
                    $seen = $case->readAll($tenant);
                } catch (Throwable $exception) {
                    $failures[] = sprintf(
                        '%s: tenant %d could not read its own data: %s',
                        self::describe($case),
                        $id,
                        $exception->getMessage(),
                    );

                    continue;
                }

                if (! in_array($own, $seen, true)) {
                    $failures[] = sprintf(
                        '%s: tenant %d cannot see its own marker [%s]. It saw [%s]. A surface that holds nothing '
                        .'proves no isolation.',
                        self::describe($case),
                        $id,
                        $own,
                        implode(', ', $seen),
                    );
                }

                foreach ($markers as $otherId => $otherMarker) {
                    if ($otherId === $id) {
                        continue;
                    }

                    if (in_array($otherMarker, $seen, true)) {
                        $failures[] = sprintf(
                            '%s: tenant %d can see tenant %d\'s marker [%s]. This is a tenant isolation break '
                            .'(AGENTS.md rule 9).',
                            self::describe($case),
                            $id,
                            $otherId,
                            $otherMarker,
                        );
                    }
                }
            }
        }

        return $failures;
    }

    /**
     * Question 3: with no tenant current, the read is refused or sees nothing.
     *
     * @param  list<IsolationCase>  $cases
     * @param  array<int, string>  $markers
     * @return list<string>
     */
    private static function readWithNoTenant(array $cases, array $markers): array
    {
        $failures = [];

        foreach ($cases as $case) {
            try {
                $seen = $case->readWithoutTenant();
            } catch (Throwable) {
                // Refused. Fail-closed is the answer OTS wants here.
                continue;
            }

            foreach ($markers as $id => $marker) {
                if (in_array($marker, $seen, true)) {
                    $failures[] = sprintf(
                        '%s: with no tenant current, tenant %d\'s marker [%s] is still readable. The read was not '
                        .'refused and the resource still holds the last tenant\'s data.',
                        self::describe($case),
                        $id,
                        $marker,
                    );
                }
            }
        }

        return $failures;
    }

    private static function describe(IsolationCase $case): string
    {
        return $case->surface()->value.' / '.$case->name();
    }
}
