<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Exceptions;

use OpenTibbStack\Core\Enums\TenantCreationStep;
use RuntimeException;
use Throwable;

/**
 * Creating a tenant stopped, and this says where and what is left behind
 * (Phase 1 deliverable 4, task T6).
 *
 * The message is written for the operator who just ran the command: which step
 * failed, which tenant row exists, what the rollback managed to remove, and
 * whether the subdomain can be tried again. The reason MySQL gave is the
 * previous exception, never part of this message, because a `QueryException`
 * carries the statement and one of the statements on this path carries a
 * credential (AGENTS.md rules 11 and 12).
 *
 * Since task T12b that previous exception is not the `QueryException` either.
 * `CreateTenant` replaces one with its SQLSTATE and driver error number before
 * attaching it — see `OpenTibbStack\Core\Database\DriverDiagnosis` — because
 * the insert's bindings are the practice name and the subdomain, the driver's
 * message for a duplicate names the colliding subdomain, and every database
 * exception names the host and the database. The provisioner's own failures are
 * attached unchanged: they already carry the driver's reason without the
 * statement. A caller that passes its own previous exception is responsible for
 * what that one carries.
 *
 * A tenant is named by `id` and by `subdomain` and never by `name`: the practice
 * name is classified `encrypted` (decision 0015) and an exception message is
 * exactly the kind of place it must not reach.
 *
 * Published surface (decision 0014 section 2), so it names enums and scalars
 * only and nothing internal.
 */
final class TenantCreationFailed extends RuntimeException
{
    /**
     * @param  int|null  $tenantId  The tenant row that exists, or null when the
     *                              insert itself rolled back.
     * @param  list<string>  $cleaned  What the rollback removed, as short slugs:
     *                                 `account`, `tables`. Empty when there was
     *                                 nothing to remove or nothing could be.
     */
    private function __construct(
        string $message,
        public readonly TenantCreationStep $step,
        public readonly ?int $tenantId,
        public readonly array $cleaned,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }

    /**
     * The insert rolled back, so there is no tenant and no name was consumed.
     *
     * `$why` is a short phrase this class writes, not a driver message: the
     * most common cause by far is a subdomain that is already taken, and
     * "already taken" is what an operator can act on.
     */
    public static function atRowInsert(string $why, ?Throwable $previous = null): self
    {
        return new self(
            sprintf(
                'The tenant was not created: %s. Nothing was written and no database, MySQL account or '
                .'subdomain was consumed.',
                $why,
            ),
            TenantCreationStep::Row,
            null,
            [],
            $previous,
        );
    }

    /**
     * A step after the insert failed. The row stays `suspended`.
     *
     * @param  list<string>  $cleaned
     */
    public static function atStep(
        TenantCreationStep $step,
        int $tenantId,
        array $cleaned,
        ?Throwable $previous = null,
    ): self {
        return new self(
            sprintf(
                'Creating tenant [%d] failed at the [%s] step. The tenant stays suspended, %s %s',
                $tenantId,
                $step->value,
                $cleaned === []
                    ? 'nothing was removed by the rollback'
                    : 'the rollback removed ['.implode(', ', $cleaned).']',
                $step->spendsTheSubdomain()
                    ? 'and the row and its subdomain are spent: choose a different subdomain for the next '
                        .'attempt.'
                    : 'and the subdomain is still free.',
            ),
            $step,
            $tenantId,
            $cleaned,
            $previous,
        );
    }

    /**
     * The practice name is not storable.
     *
     * The value is never quoted back: see the class docblock. Only its length is
     * reported, which is what the operator has to change.
     */
    public static function nameNotStorable(int $length, int $maxLength): self
    {
        return new self(
            sprintf(
                'A practice name is between 1 and %d characters; this one is %d. The name itself is not '
                .'reported: it is treated as encrypted data (decision 0015).',
                $maxLength,
                $length,
            ),
            TenantCreationStep::Row,
            null,
            [],
        );
    }
}
