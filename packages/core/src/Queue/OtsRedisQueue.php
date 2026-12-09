<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Queue;

use BackedEnum;
use DateInterval;
use DateTimeInterface;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\RedisQueue;
use Illuminate\Redis\Connections\Connection;
use OpenTibbStack\Core\Exceptions\TenantJobRefused;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantQueue;
use ReflectionClass;
use Spatie\Multitenancy\Jobs\NotTenantAware;
use Spatie\Multitenancy\Jobs\TenantAware;
use UnitEnum;

/**
 * The Redis queue, with every queue name scoped to a tenant (Phase 1
 * deliverable 5, task T9).
 *
 * `AGENTS.md` rule 8 says queues are always tenant-scoped. spatie's package
 * scopes a job's *payload* — the tenant id travels in it and is made current
 * before the job runs — and does nothing at all to the queue name, so without
 * this class every practice's jobs sit in one Redis list. This class is the half
 * that makes the list itself a tenant's.
 *
 * ## It never reads `$this->default`
 *
 * This is the single most important thing about this class, and the reason it
 * overrides the two methods it does.
 *
 * `RedisQueue::getQueue()` and `getQueueRedisKey()` both evaluate
 * `enum_value($queue) ?: $this->default` before anything else sees the argument,
 * and `$this->default` is the `queue` key of the connection configuration, read
 * once when the connection was first resolved. A connection resolved before any
 * tenant was current therefore carries the central queue name inside it — and
 * `dispatch($job)` with no queue of its own becomes indistinguishable from a
 * dispatch that asked for the central queue by name. The job goes to the central
 * queue, silently, and the measured proof is
 * `skeleton/tests/Feature/TenantQueueNameTest.php`, which resolves the
 * connection before making a tenant current precisely so that an implementation
 * reading `$this->default` fails it.
 *
 * So both funnels are overridden, `$this->default` is never consulted, and a
 * `null` queue keeps its meaning all the way down: *nothing was asked for*.
 * Every other method on the parent — `push`, `pushRaw`, `later`, `laterRaw`,
 * `bulk`, `pop`, `size`, `clear`, `migrate`, `deleteReserved` and the three
 * queue readers — reaches Redis through one of the two, so scoping one place
 * covers all of them.
 *
 * ## The three rules
 *
 * {@see resolveOtsQueue()} is the whole policy:
 *
 *  1. **`null` or `''`** — nothing asked for. The current tenant's queue, or
 *     `ots-central` when no tenant is current.
 *  2. **{@see TenantQueueName::Central}** — this class decided, for a job that
 *     is not tenant-aware. Used as given.
 *  3. **a string** — a caller's. Laravel's queue routing is applied first, then:
 *     an already-qualified OTS name is used unchanged if it is this tenant's or
 *     the central one and **refused** if it is another tenant's; anything else is
 *     a lane, and becomes a lane of this tenant's queue, or of the central queue
 *     when no tenant is current.
 *
 * Rule 3's refusal is what stops `->onQueue('ots-t-9')` moving tenant 7's work
 * onto tenant 9's list, and what stops a worker popping another tenant's queue
 * while a tenant is current. Its idempotence — a qualified name passes through
 * unchanged — is what makes `queue:retry` work, since that re-pushes a job with
 * the queue name stored in its payload.
 *
 * ## Dispatch fails closed
 *
 * `push()`, `later()` and `bulk()` are the three methods that receive the job
 * itself, so they are where tenant-awareness is decided — by reflection on the
 * object or class name, never by reading the serialised payload, so
 * `unserialize()` is never called here (`skeleton/phpstan-disallowed.neon` bans
 * it, and a payload an attacker who reached Redis controls is the last thing to
 * unserialise). A tenant-aware job dispatched with no tenant current is
 * **refused**: it is not queued centrally, it is not queued at all.
 *
 * Each of the three resolves the queue and then calls its parent, rather than
 * reimplementing the parent's body. The resolved value is what the parent
 * captures, including on the `afterCommit()` path where the push is deferred to
 * `db.transactions` — so a job dispatched for tenant A commits to tenant A's
 * queue whatever is current by then.
 *
 * Internal (decision 0014 section 3).
 */
final class OtsRedisQueue extends RedisQueue
{
    /**
     * The driver name `config/queue.php` points at.
     *
     * A constant for the same reason `TenantConnection::NAME` is one: no caller
     * gets to spell a driver name by hand, and the configuration test pins this
     * exact string.
     */
    public const string DRIVER = 'ots-redis';

    /**
     * Push a job, refusing a tenant-aware one with no tenant current.
     *
     * @param  object|string  $job
     * @param  mixed  $data
     * @param  UnitEnum|string|null  $queue
     * @return mixed
     */
    public function push($job, $data = '', $queue = null)
    {
        return parent::push($job, $data, $this->queueForJob($job, $queue));
    }

    /**
     * @param  DateTimeInterface|DateInterval|int  $delay
     * @param  object|string  $job
     * @param  mixed  $data
     * @param  UnitEnum|string|null  $queue
     * @return mixed
     */
    public function later($delay, $job, $data = '', $queue = null)
    {
        return parent::later($delay, $job, $data, $this->queueForJob($job, $queue));
    }

    /**
     * Push many jobs, deciding tenant-awareness once for the batch.
     *
     * Every job in a bulk goes to one queue, so one answer has to cover them
     * all. If **any** job in the batch is tenant-aware the batch is treated as
     * tenant-aware, which fails closed: a mixed batch is refused with no tenant
     * current rather than quietly put on the central queue.
     *
     * @param  array<array-key, mixed>  $jobs
     * @param  mixed  $data
     * @param  UnitEnum|string|null  $queue
     * @return void
     */
    public function bulk($jobs, $data = '', $queue = null)
    {
        parent::bulk($jobs, $data, $this->queueForBatch($jobs, $queue));
    }

    /**
     * Reserve the next job from a queue.
     *
     * Resolved before the parent runs so the `RedisJob` carries the resolved
     * name: the parent builds it from `enum_value($queue) ?: $this->default`,
     * and the run-time gate compares the tenant in that name against the tenant
     * in the payload. A job that reported the connection's default queue instead
     * would make that comparison meaningless.
     *
     * @param  UnitEnum|string|null  $queue
     * @return Job|null
     */
    public function pop($queue = null, $index = 0)
    {
        return parent::pop($this->resolveOtsQueue($queue), $index);
    }

    /**
     * @param  UnitEnum|string|null  $queue
     */
    public function getQueue($queue): string
    {
        return 'queues:'.$this->resolveOtsQueue($queue);
    }

    /**
     * @param  UnitEnum|string|null  $queue
     */
    protected function getQueueRedisKey($queue = null): string
    {
        $name = $this->resolveOtsQueue($queue);

        return $this->isClusterConnection() && ! Connection::hasHashTag($name)
            ? 'queues:{'.$name.'}'
            : 'queues:'.$name;
    }

    /**
     * The queue name, by the three rules in the class docblock.
     *
     * @param  UnitEnum|string|null  $queue
     */
    private function resolveOtsQueue(mixed $queue): string
    {
        if ($queue instanceof TenantQueueName) {
            return match ($queue) {
                TenantQueueName::Central => TenantQueue::central(),
            };
        }

        $current = Tenant::current();

        $given = self::nameOf($queue);

        if ($given === null) {
            // Rule 1: nothing was asked for.
            return $current instanceof Tenant
                ? TenantQueue::forTenant($current)
                : TenantQueue::central();
        }

        // Rule 3. Laravel's own queue routing gets to rewrite a caller's name
        // first, so a routed name is then subject to the same checks as the one
        // the caller typed.
        $routed = parent::resolveQueue($given);

        if (TenantQueue::isValid($routed)) {
            return $this->checkQualified($routed, $current);
        }

        return $current instanceof Tenant
            ? TenantQueue::forTenant($current, $routed)
            : TenantQueue::central($routed);
    }

    /**
     * An already-qualified OTS name: unchanged, or refused.
     */
    private function checkQualified(string $name, ?Tenant $current): string
    {
        if (TenantQueue::isCentral($name)) {
            return $name;
        }

        $owner = TenantQueue::tenantIdIn($name);

        if ($current === null || $owner === null || $owner === $current->id) {
            return $name;
        }

        throw TenantJobRefused::queueBelongsToAnotherTenant($name, $current->id);
    }

    /**
     * A queue argument as a non-empty string, or null when nothing was asked
     * for.
     *
     * Laravel's own `enum_value()` helper does this, and is deliberately not
     * used: it is a global function, so the static analysis the full check
     * command runs cannot see it. The two cases it handles are handled here
     * instead, where they are typed.
     */
    private static function nameOf(mixed $queue): ?string
    {
        if ($queue instanceof BackedEnum) {
            $value = $queue->value;

            $queue = is_string($value) ? $value : (string) $value;
        } elseif ($queue instanceof UnitEnum) {
            $queue = $queue->name;
        }

        if (! is_string($queue) || $queue === '') {
            return null;
        }

        return $queue;
    }

    /**
     * The queue one job should go to, deciding tenant-awareness.
     *
     * @param  UnitEnum|string|null  $queue
     * @return UnitEnum|string
     */
    private function queueForJob(mixed $job, mixed $queue): mixed
    {
        if ($this->isTenantAware($job)) {
            if (! Tenant::checkCurrent()) {
                throw TenantJobRefused::noTenantAtDispatch($this->describe($job));
            }

            // Resolved now rather than left null, so a deferred afterCommit push
            // lands on the tenant that dispatched it and not on whatever is
            // current when the transaction commits.
            return $this->resolveOtsQueue($queue);
        }

        return $this->centralFor($queue, $this->describe($job));
    }

    /**
     * The queue a whole bulk should go to.
     *
     * @param  UnitEnum|string|null  $queue
     * @return UnitEnum|string
     */
    private function queueForBatch(mixed $jobs, mixed $queue): mixed
    {
        $first = null;

        foreach (is_array($jobs) ? $jobs : [$jobs] as $job) {
            if (! is_object($job) && ! is_string($job)) {
                continue;
            }

            $first ??= $job;

            if ($this->isTenantAware($job)) {
                return $this->queueForJob($job, $queue);
            }
        }

        return $this->centralFor($queue, $first === null ? 'a bulk of jobs' : $this->describe($first));
    }

    /**
     * The central queue, keeping a caller's lane.
     *
     * A job that is not tenant-aware may name a lane, and it may name the
     * central queue, but it may not name a tenant's queue: central work on a
     * practice's own list is the mismatch the run-time gate refuses, so it is
     * refused here where the dispatch site is still on the stack.
     *
     * @param  UnitEnum|string|null  $queue
     * @return UnitEnum|string
     */
    private function centralFor(mixed $queue, string $job): mixed
    {
        $given = self::nameOf($queue);

        if ($given === null) {
            return TenantQueueName::Central;
        }

        if (TenantQueue::isValid($given)) {
            if (TenantQueue::isCentral($given)) {
                return $given;
            }

            throw TenantJobRefused::centralJobOnTenantQueue($given, $job);
        }

        return TenantQueue::central($given);
    }

    /**
     * Whether this job is tenant-aware, by the same rules spatie applies.
     *
     * Read off the class, never off a serialised payload. The order is spatie's:
     * the opt-in interface, the opt-out interface, the two configured lists,
     * then the configured default.
     *
     * **A job whose class cannot be resolved is tenant-aware**, which fails
     * closed: a tenant-aware job with no tenant current is refused, where
     * guessing "central" would run unknown work on the central side. This covers
     * `push('Some\Class@method')` for a class that is not installed, and
     * anything pushed by something other than Laravel's dispatcher.
     */
    private function isTenantAware(mixed $job): bool
    {
        if (is_object($job)) {
            $class = $job::class;
        } elseif (is_string($job)) {
            $class = explode('@', $job)[0];
        } else {
            return true;
        }

        if (! class_exists($class)) {
            return true;
        }

        $reflection = new ReflectionClass($class);

        $aware = config('multitenancy.tenant_aware_interface', TenantAware::class);
        $notAware = config('multitenancy.not_tenant_aware_interface', NotTenantAware::class);

        if (is_string($aware) && $aware !== '' && $reflection->implementsInterface($aware)) {
            return true;
        }

        if (is_string($notAware) && $notAware !== '' && $reflection->implementsInterface($notAware)) {
            return false;
        }

        if (in_array($reflection->name, $this->configuredList('multitenancy.tenant_aware_jobs'), true)) {
            return true;
        }

        if (in_array($reflection->name, $this->configuredList('multitenancy.not_tenant_aware_jobs'), true)) {
            return false;
        }

        return config('multitenancy.queues_are_tenant_aware_by_default') === true;
    }

    /**
     * One of the two configured job lists, as strings.
     *
     * @return list<string>
     */
    private function configuredList(string $key): array
    {
        $configured = config($key);

        if (! is_array($configured)) {
            return [];
        }

        $names = [];

        foreach ($configured as $name) {
            if (is_string($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * A job's class name, for a refusal message.
     *
     * A class name and nothing from the job's own data (`AGENTS.md` rule 11).
     */
    private function describe(mixed $job): string
    {
        if (is_object($job)) {
            return $job::class;
        }

        return is_string($job) ? $job : get_debug_type($job);
    }
}
