<?php

declare(strict_types=1);

namespace Tests\Support\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use Spatie\Multitenancy\Jobs\TenantAware;

/**
 * A queued job that writes one row into the current tenant's database (Phase 1
 * task T10).
 *
 * The sibling of {@see TenantProbeJob}, which records what was current and
 * writes nothing. This one exists for the half of decision 0008 that T10
 * enforces: a job may run for a read-only tenant — T9 admits those, because the
 * work that keeps a practice's records readable has to keep running — and the
 * write it then attempts is refused by the write gate, from inside the job,
 * without the job having asked for a check.
 *
 * It names the tenant connection because it is a probe for exactly that
 * connection, and because no table it touches exists on any other. A feature job
 * would use an Eloquent model instead and reach the same gate.
 *
 * The marker is an opaque string the test generates, never personal or clinical
 * data (`AGENTS.md` rule 11), and it is the job's only constructor argument —
 * never a record, because a failed job's payload is stored in the landlord
 * database (`skeleton/README.md`).
 */
final class TenantWritingProbeJob implements ShouldQueue, TenantAware
{
    use Queueable;

    public function __construct(
        public readonly string $table,
        public readonly string $column,
        public readonly string $marker,
    ) {}

    public function handle(): void
    {
        DB::connection(TenantConnection::NAME)
            ->table($this->table)
            ->insert([$this->column => $this->marker]);
    }
}
