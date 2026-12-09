<?php

declare(strict_types=1);

namespace Tests\Support\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Spatie\Multitenancy\Jobs\NotTenantAware;

/**
 * Central work: a queued job that is not a tenant's (Phase 1 task T9).
 *
 * `NotTenantAware` is how central code opts out, and it has to opt out: OTS sets
 * `queues_are_tenant_aware_by_default` to true, so a job that says nothing is
 * tenant-aware and is refused at dispatch when no tenant is current.
 *
 * It records which tenant was current while it ran, which for this job must
 * always be none — spatie forgets the tenant before a job that is not
 * tenant-aware runs, whatever the previous job left current.
 */
final class CentralProbeJob implements NotTenantAware, ShouldQueue
{
    use Queueable;

    /**
     * One entry per run: the marker, and the tenant that was current, which
     * must be null.
     *
     * @var list<array{marker: string, tenant: int|null}>
     */
    public static array $ran = [];

    public function __construct(public readonly string $marker) {}

    public static function forget(): void
    {
        self::$ran = [];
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
