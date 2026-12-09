<?php

declare(strict_types=1);

namespace Tests\Isolation\Cases;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Queue;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Tests\Isolation\IsolationCase;
use Tests\Isolation\IsolationSurface;

/**
 * Queued job payloads and the queue a job sits on (Phase 1 acceptance check "A
 * request on tenant A's subdomain can never read tenant B's … queued job data",
 * task T9).
 *
 * Wired by `OpenTibbStack\Core\Queue\OtsRedisQueue`, which composes every queue
 * name from the current tenant: `ots-t-<id>` while a tenant is current,
 * `ots-central` when none is.
 *
 * ## One push, no name, every tenant
 *
 * Every tenant pushes with **no queue name at all**, which is what makes the
 * read meaningful: nothing here composes a tenant-specific queue, so the only
 * thing that can keep two practices apart is the name the framework resolves
 * (`AGENTS.md` rule 5). A case that pushed to `ots-t-7` by hand would prove its
 * own arithmetic.
 *
 * ## Why a raw payload and not a job class
 *
 * {@see write()} pushes one JSON payload through the application's own queue
 * connection and {@see readAll()} pops it back and reads the marker out of the
 * raw body. No job class, nothing executed, and — the point — no
 * `unserialize()`: reading a marker out of a real job's payload would mean
 * unserialising `data.command`, and running the job to find out what it saw
 * would prove two surfaces at once and fail for reasons that have nothing to do
 * with the queue.
 *
 * Popping is a destructive read, so {@see readAll()} puts nothing back: the
 * matrix reads once per tenant, which is what it needs. {@see forget()} drains
 * whatever is left. The suite never flushes a Redis database and never deletes a
 * key it did not write.
 */
final class QueueIsolationCase implements IsolationCase
{
    /**
     * The payload field the marker travels in. Not a field Laravel reads, so
     * nothing in the queue machinery touches it.
     */
    public const string MARKER_FIELD = 'ots_isolation_marker';

    /**
     * The display name every probe payload carries, so a payload this case
     * pushed is recognisable in a failure message.
     */
    public const string DISPLAY_NAME = 'ots-queue-isolation-probe';

    /**
     * How many pops {@see readAll()} will make before giving up.
     *
     * A bound rather than "until empty", so a queue something else is writing to
     * cannot turn a test into an endless loop.
     */
    private const int MAX_POPS = 20;

    public function surface(): IsolationSurface
    {
        return IsolationSurface::Queue;
    }

    public function name(): string
    {
        return 'probe a payload on the default queue connection';
    }

    /**
     * Nothing to prepare: a Redis list needs no schema, and the connection is
     * the application's own.
     */
    public function prepare(Tenant $tenant): void {}

    public function write(Tenant $tenant, string $marker): void
    {
        Queue::pushRaw($this->payload($marker));
    }

    /**
     * Every marker the current tenant can see on its own queue.
     *
     * @return list<string>
     */
    public function readAll(Tenant $tenant): array
    {
        $markers = [];

        for ($pop = 0; $pop < self::MAX_POPS; $pop++) {
            $job = Queue::pop();

            if (! $job instanceof Job) {
                break;
            }

            $marker = $this->markerIn($job->getRawBody());

            $job->delete();

            if ($marker !== null) {
                $markers[] = $marker;
            }
        }

        return $markers;
    }

    /**
     * With no tenant current the queue is `ots-central`, where no tenant's
     * payload is, so this finds nothing. A queue name left on the last tenant's
     * — which is what every queue did before task T9 — would answer with that
     * tenant's marker and fail the matrix here.
     *
     * @return list<string>
     */
    public function readWithoutTenant(): array
    {
        return $this->readAll(new Tenant);
    }

    /**
     * Drain this tenant's queue. Called with the tenant current.
     */
    public function forget(): void
    {
        $this->readAll(new Tenant);
    }

    /**
     * One probe payload.
     *
     * The shape Laravel's own payloads have, so the queue machinery is happy
     * with it, plus the marker in a field of this case's own. The marker is an
     * opaque string the harness generates, never personal or clinical data
     * (`AGENTS.md` rule 11).
     */
    private function payload(string $marker): string
    {
        return (string) json_encode([
            'uuid' => $marker,
            'id' => $marker,
            'displayName' => self::DISPLAY_NAME,
            'job' => self::DISPLAY_NAME,
            'maxTries' => 1,
            'attempts' => 0,
            'data' => [],
            self::MARKER_FIELD => $marker,
        ]);
    }

    /**
     * The marker in a raw payload, or null when it is not one of ours.
     */
    private function markerIn(string $body): ?string
    {
        $decoded = json_decode($body, true);

        if (! is_array($decoded)) {
            return null;
        }

        $marker = $decoded[self::MARKER_FIELD] ?? null;

        return is_string($marker) ? $marker : null;
    }
}
