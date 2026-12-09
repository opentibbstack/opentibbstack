<?php

declare(strict_types=1);

namespace Tests\Support\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Spatie\Multitenancy\Jobs\TenantAware;

/**
 * A queued job that records which tenant was current while it ran (Phase 1
 * task T9).
 *
 * Tenant-aware explicitly rather than by the configured default, so a test that
 * asserts the default is a separate test and this one is never the thing that
 * proves it.
 *
 * It records into a static array rather than into a database or the cache: the
 * worker runs in the same process as the test, and the point is which tenant was
 * current, which must not depend on a surface that is itself under test.
 *
 * The marker is an opaque string the test generates, never personal or clinical
 * data (`AGENTS.md` rule 11), and the job's only constructor argument is that
 * string — never a record, for the reason `skeleton/README.md` gives: a failed
 * job's payload is stored in the landlord database.
 */
final class TenantProbeJob implements ShouldQueue, TenantAware
{
    use Queueable;

    /**
     * One entry per run: the marker it was given, and the id of the tenant that
     * was current while it ran, or null if there was none.
     *
     * @var list<array{marker: string, tenant: int|null}>
     */
    public static array $ran = [];

    public function __construct(public readonly string $marker) {}

    public static function forget(): void
    {
        self::$ran = [];
    }

    /**
     * The markers seen by runs that happened under one tenant.
     *
     * @return list<string>
     */
    public static function markersFor(?int $tenantId): array
    {
        $markers = [];

        foreach (self::$ran as $run) {
            if ($run['tenant'] === $tenantId) {
                $markers[] = $run['marker'];
            }
        }

        return $markers;
    }

    public function handle(): void
    {
        $current = Tenant::current();

        self::$ran[] = [
            'marker' => $this->marker,
            'tenant' => $current === null ? null : (int) $current->getKey(),
        ];
    }
}
