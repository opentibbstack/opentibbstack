<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Console;

use Illuminate\Cache\Lock;
use Illuminate\Console\Command;
use Throwable;

/**
 * How a migration command takes, holds and reports the mandatory lock (Phase 1
 * task T8).
 *
 * The lock itself is {@see MigrationLock}; this is the operator-facing half,
 * shared by `ots:migrate-landlord` and `ots:migrate-tenants` so the two print
 * the same three refusals in the same words.
 *
 * Every path here ends in a refusal and a non-zero exit, never in a run without
 * the lock:
 *
 *  - another run holds it — say who, and for how much longer;
 *  - Redis cannot be reached — say so, and name the two variables to check;
 *  - the lock was lost while the run was in progress — stop where it got to.
 *
 * Nothing is printed from a driver exception. A Redis error can carry the host
 * and the password from the connection string (AGENTS.md rule 12), so the
 * exception goes to the application log through `report()` and the operator gets
 * a sentence written here.
 *
 * @phpstan-require-extends Command
 */
trait HoldsMigrationLock
{
    /**
     * Take the lock, or print why it was refused.
     *
     * @return Lock|null Null when the command must exit non-zero without doing
     *                   any work.
     */
    protected function takeMigrationLock(MigrationLock $locks, string $key): ?Lock
    {
        try {
            $lock = $locks->take($key);
        } catch (Throwable $exception) {
            report($exception);

            $this->components->error(sprintf(
                'The migration lock could not be taken because Redis could not be reached, so nothing was migrated. '
                .'The lock is mandatory: a migration run without it can migrate one database twice (MASTERPLAN '
                .'Phase 1 task T8). Check REDIS_HOST and REDIS_PORT, and see the application log.',
            ));

            return null;
        }

        if ($lock !== null) {
            return $lock;
        }

        $this->components->error($this->lockHeldMessage($locks, $key));

        return null;
    }

    /**
     * Release the lock, and say so if that failed.
     *
     * A failed release is not a failed run: the key carries a TTL, so it expires
     * on its own and the next run takes it. Worth printing all the same, because
     * until then every other app server is refused.
     */
    protected function releaseMigrationLock(Lock $lock, MigrationLock $locks, string $key): void
    {
        try {
            $lock->release();
        } catch (Throwable $exception) {
            report($exception);

            $this->components->warn(sprintf(
                'The run finished but the migration lock [%s] could not be released, so it will stay until it '
                .'expires (%d seconds from when it was taken). See the application log.',
                $locks->fullKey($key),
                $locks->ttl(),
            ));
        }
    }

    /**
     * Whether the lock is still ours, refreshed for another full TTL.
     *
     * Called between units of work, never inside one. False means the lock
     * expired and someone else has it, and the caller must stop: carrying on
     * would be the two-runs-at-once case this lock exists to prevent.
     *
     * A Redis failure here is also false. The run cannot prove it still holds
     * the lock, so it must behave as though it does not.
     */
    protected function migrationLockIsStillOurs(Lock $lock): bool
    {
        try {
            return $lock->refresh();
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * What is printed when the run stops because the lock was lost.
     */
    protected function lockLostMessage(MigrationLock $locks, string $key, int $done): string
    {
        return sprintf(
            'The migration lock [%s] expired and could not be refreshed, so this run stopped after %d unit(s) of '
            .'work rather than continue unlocked. Nothing was repaired. The lock lives for %d seconds and is '
            .'refreshed between units, so a single migration that runs for longer than that needs a higher %s.',
            $locks->fullKey($key),
            $done,
            $locks->ttl(),
            MigrationLock::TTL_ENV_KEY,
        );
    }

    /**
     * What is printed when another run holds the lock.
     *
     * The holder's host and pid are infrastructure, not personal data, and they
     * are the two facts an operator needs to find the other run. A holder that
     * cannot be read — the key expired between the failed acquisition and this
     * read, or Redis went away — is reported as unknown rather than guessed at.
     */
    private function lockHeldMessage(MigrationLock $locks, string $key): string
    {
        try {
            $holder = $locks->holder($key);
        } catch (Throwable $exception) {
            report($exception);

            $holder = ['owner' => null, 'expires_in' => null];
        }

        return sprintf(
            'Another run holds the migration lock, so nothing was migrated. Held by [%s]%s. This lock is '
            .'platform-wide: it is the Redis key [%s], not a file on this host, so the other run may be on another '
            .'app server.',
            $holder['owner'] ?? 'unknown',
            $holder['expires_in'] === null ? '' : sprintf(', expiring in %d second(s)', $holder['expires_in']),
            $locks->fullKey($key),
        );
    }
}
