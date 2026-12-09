<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Queue;

/**
 * "This queue has already been decided, do not scope it to the current tenant"
 * (Phase 1 task T9).
 *
 * {@see OtsRedisQueue} has to tell three things apart, and they all arrive in
 * the same `$queue` argument:
 *
 *  1. **nothing was asked for** — `dispatch($job)`, `pushRaw($payload)`,
 *     `pop()`. `null`, and the answer is the current tenant's queue.
 *  2. **a caller asked for something** — `->onQueue('high')`,
 *     `queue:work --queue=…`, the name `queue:retry` re-pushes with. A string,
 *     and the answer is that name scoped, or refused if it is another tenant's.
 *  3. **the queue class itself decided** — the central queue, for a job that
 *     opted out of tenancy with `NotTenantAware`. This enum.
 *
 * ## Why a sentinel rather than the string
 *
 * Passing the literal `ots-central` would work today, because the rule for an
 * already-qualified central name is the same whoever supplied it. The sentinel
 * earns its place on the deferred path. `Queue::enqueueUsing()` hands the push
 * to `db.transactions` for a job that opted into `afterCommit()`, so the actual
 * push happens later — possibly with a different tenant current, or none. A
 * value that has to be re-derived from the current tenant at that moment would
 * be wrong; an enum case is immutable and context-free, so what the push does at
 * commit time is exactly what was decided at dispatch time. Case 2 gets the same
 * guarantee by resolving to a concrete string at dispatch, and case 1 is the
 * only one that is deliberately resolved late.
 *
 * It is a `UnitEnum` and not a value object because that is what the framework's
 * own type allows: `$queue` is `\UnitEnum|string|null` throughout
 * `Illuminate\Queue`, so this travels in contract rather than as a smuggled
 * object.
 *
 * ## It is internal, and the language cannot enforce that
 *
 * PHP has no way to stop other code referencing a public enum case, and this one
 * has to be public for {@see OtsRedisQueue} to read it. Nothing in the language
 * prevents an application or a module writing
 * `->onQueue(TenantQueueName::Central)` and putting a tenant's job on the
 * central queue with no tenant check at dispatch at all.
 *
 * **Deptrac is the guard, not the language.** This enum sits in
 * `OpenTibbStack\Core\Queue`, which is the `CoreInternal` layer (decision 0014
 * section 3), and no module, UI or app layer may depend on `CoreInternal`
 * (section 4) — so a reference from outside core fails the architecture check in
 * the full check command. That is the whole of the enforcement, and a reviewer
 * should not expect the type system to add to it. The run-time gate is the
 * second wall: a tenant-aware job that reached the central queue by any route is
 * refused as `TenantJobRefusalReason::QueueTenantMismatch` rather than run.
 *
 * Internal (decision 0014 section 3).
 */
enum TenantQueueName
{
    /**
     * The central queue, decided by the queue class because the job is not
     * tenant-aware.
     *
     * One case, and there can only be one: a tenant queue name contains a
     * tenant id, so it cannot be a case. Those are resolved to a string at
     * dispatch instead, which gives the same deferral guarantee.
     */
    case Central;
}
