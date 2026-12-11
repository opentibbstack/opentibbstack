<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Audit;

use InvalidArgumentException;

/**
 * The name of an audited action: `tenant.created`, `landlord.migrated` (task
 * T-A2).
 *
 * A validated string rather than an enum. An enum would be the published list
 * of every action in the system, and that list is not knowable in Phase 1:
 * actions arrive with accounts (Phase 2), the audit viewer (Phase 4), modules
 * (Phase 6) and every module an operator writes. A closed enum now would mean
 * either a proposal per feature or an `Other` case that defeats the point.
 *
 * What is enforced is the shape, because an action name is what the audit
 * viewer filters on, what the indexed `action` column holds, and what a human
 * reads in a report:
 *
 *  - lowercase ASCII, digits and underscores, in dotted segments, so
 *    `tenant.state_changed` is a name and `Tenant Suspended!` is not;
 *  - at least two segments, so every action says what it is about before it
 *    says what happened;
 *  - at most 64 characters, matching the column.
 *
 * Phase 4 publishes the list of core action names as documentation and the
 * audit viewer's filter list. It does not turn this into an enum.
 */
final readonly class AuditAction
{
    /**
     * Matches the `action` column in the `landlord_audit` migration.
     */
    public const int MAX_LENGTH = 64;

    /**
     * Anchored with `\A`, `\z` and the `D` modifier, as every validating
     * pattern in OTS is: `$` on its own also matches immediately before a
     * trailing newline, so `/^…$/` accepts `"tenant.created\n"` (task T12b).
     */
    private const string PATTERN = '/\A[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+\z/D';

    private function __construct(public string $value) {}

    public static function of(string $action): self
    {
        if ($action === '' || mb_strlen($action) > self::MAX_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'An audit action name is between 1 and %d characters; [%s] is %d.',
                self::MAX_LENGTH,
                $action,
                mb_strlen($action),
            ));
        }

        if (preg_match(self::PATTERN, $action) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'An audit action name is lowercase dotted segments of letters, digits and underscores, with at '
                .'least two segments, such as [tenant.created]. [%s] is not.',
                $action,
            ));
        }

        return new self($action);
    }
}
