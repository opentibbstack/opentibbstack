<?php

declare(strict_types=1);

namespace Tests\Isolation;

use Closure;

/**
 * A tenant-scoped resource that is not tenant-aware yet, with a witness that
 * proves it (Phase 1 deliverable 9, task T7).
 *
 * The problem this solves: four of the five surfaces in MASTERPLAN Phase 1
 * deliverable 5 do not follow a tenant yet — the cache and the queue arrive in
 * tasks T8 and T9, the session with them, file storage in Phase 7 — and two
 * more are named per-tenant by decision files that land in Phase 3. An
 * isolation harness has three ways to handle that, and two of them are wrong:
 *
 *  - **Skip the surface.** Forbidden: a skipped check reports isolation that
 *    was never proved (AGENTS.md rule 27).
 *  - **Write a case anyway.** Worse: the cache is one shared store today, so a
 *    "cache isolation" test would either fail or pass by writing and reading the
 *    same key twice. A green suite would then say the cache is isolated.
 *  - **Say it is unwired, and prove that too.** This class.
 *
 * ## The witness runs the assertion backwards
 *
 * A pending surface carries a closure that must be **true while the surface is
 * unwired**, and the coverage test asserts it. So the entry is not a comment: it
 * is a measured statement about the configuration as it is now. The day the
 * surface is wired, the witness goes false and the suite fails, naming the
 * surface and telling whoever wired it to register an {@see IsolationCase} and
 * remove the entry. The weaker check is replaced by the stronger one at exactly
 * the moment the stronger one becomes possible.
 *
 * A witness must assert the concrete absent thing — no switch-tenant task for
 * this surface, and the configured store is the shared one — never a general
 * truth. A witness that cannot go false would re-create the vacuous pass from
 * the other side, so each one also carries {@see $witnessExpression}, the
 * expression in words, which the coverage test prints and a reviewer reads.
 */
final class PendingSurface
{
    /**
     * @param  IsolationSurface  $surface  The resource that is not wired yet.
     * @param  string  $reason  Why there is no case, in one line.
     * @param  string  $landsIn  The task or phase that wires it, so the failure
     *                           message can name who owns the follow-up.
     * @param  string  $witnessExpression  The witness in words, for the report
     *                                     and for the failure message.
     * @param  Closure(): bool  $stillUnwired  True while the surface is unwired.
     */
    public function __construct(
        public readonly IsolationSurface $surface,
        public readonly string $reason,
        public readonly string $landsIn,
        public readonly string $witnessExpression,
        private readonly Closure $stillUnwired,
    ) {}

    /**
     * Whether the surface is still unwired right now.
     */
    public function stillUnwired(): bool
    {
        return ($this->stillUnwired)();
    }

    /**
     * What the coverage test prints when the witness has gone false.
     */
    public function nowWiredMessage(): string
    {
        return sprintf(
            '%s (%s) is now tenant-aware: the witness [%s] no longer holds. Register an isolation case for it in '
            .'Tests\Isolation\IsolationRegistry::cases() and remove its pending entry. Declared as landing in %s.',
            $this->surface->label(),
            $this->surface->value,
            $this->witnessExpression,
            $this->landsIn,
        );
    }
}
