<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use OpenTibbStack\Core\Models\Landlord\Tenant;
use RuntimeException;

/**
 * The name of the queue a tenant's jobs sit on (Phase 1 deliverable 5,
 * task T9).
 *
 * `AGENTS.md` rule 8: "Cache keys, sessions, queues and stored files are always
 * tenant-scoped." For the queue that means the *list* a job sits on, not only
 * the tenant id inside its payload: `ots-t-7` and `ots-t-70` are two different
 * Redis lists, so a worker pointed at one cannot see the other, and an operator
 * command that drains a queue drains one practice's.
 *
 * Three shapes, and nothing else is a valid queue name in OTS:
 *
 *  - `ots-t-<id>` — one tenant's default queue;
 *  - `ots-t-<id>:<lane>` — one tenant's named lane, which is what
 *    `->onQueue('high')` means while that tenant is current;
 *  - `ots-central` and `ots-central:<lane>` — the central side, for work that is
 *    not a tenant's.
 *
 * ## Why the central side has a name
 *
 * It would be simpler to leave the central queue as whatever the configuration
 * said. It cannot be: the queue has to be able to tell "no queue was asked for"
 * from "the central queue was asked for by name", because the first means *use
 * the current tenant's queue* and the second means *do not*. A name makes that
 * difference expressible. It is also the same choice `TenantCachePrefix` made —
 * `ots:central:` rather than the empty prefix — so that a process which has
 * forgotten its tenant works in a space no tenant writes to, rather than in
 * everyone's.
 *
 * ## Generated, then checked again
 *
 * Every name here is built from a tenant's primary key and a constant prefix,
 * and {@see isValid()} re-checks the result against the pattern before anything
 * uses it. That is the discipline `AGENTS.md` rule 21 sets for an identifier the
 * framework generates, and the one `TenantNames` already follows for database
 * names: generate from an id, then prove the generated string is still on
 * pattern. A lane comes from a caller, so it is validated rather than trusted —
 * lowercase letters, digits and hyphens, at most 32 characters, which cannot
 * contain a `:` and so cannot smuggle a second segment in.
 *
 * Internal (decision 0014 section 3).
 */
final class TenantQueue
{
    /**
     * The prefix of every tenant queue name.
     */
    public const string TENANT_PREFIX = 'ots-t-';

    /**
     * The central queue. Not the empty string; see the class docblock.
     */
    public const string CENTRAL = 'ots-central';

    /**
     * What separates a queue from a lane within it.
     */
    public const string LANE_SEPARATOR = ':';

    /**
     * A lane: lowercase letters, digits and hyphens, 1 to 32 characters.
     *
     * Anchored with `\A`, `\z` and the `D` modifier, as the name pattern below
     * is and as every identifier pattern in OTS is: `$` on its own also matches
     * immediately before a trailing newline, so `/^[a-z0-9-]+$/` accepts
     * `"high\n"` (task T12b).
     */
    public const string LANE_PATTERN = '/\A[a-z0-9-]{1,32}\z/D';

    /**
     * Every name this class may produce, and the only names the queue accepts as
     * already-resolved.
     */
    public const string NAME_PATTERN = '/\Aots-(central|t-[1-9][0-9]*)(:[a-z0-9-]{1,32})?\z/D';

    private function __construct() {}

    /**
     * The queue name for one tenant id, with an optional lane.
     */
    public static function forTenantId(int $id, ?string $lane = null): string
    {
        $name = self::TENANT_PREFIX.$id.self::lane($lane);

        self::assertValid($name);

        return $name;
    }

    /**
     * The queue name for one tenant.
     */
    public static function forTenant(Tenant $tenant, ?string $lane = null): string
    {
        return self::forTenantId($tenant->id, $lane);
    }

    /**
     * The central queue name, with an optional lane.
     */
    public static function central(?string $lane = null): string
    {
        $name = self::CENTRAL.self::lane($lane);

        self::assertValid($name);

        return $name;
    }

    /**
     * Whether this is a name OTS composed.
     */
    public static function isValid(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1;
    }

    /**
     * The tenant id a queue name belongs to, or null when it is the central
     * queue or not an OTS name at all.
     */
    public static function tenantIdIn(string $name): ?int
    {
        if (! self::isValid($name)) {
            return null;
        }

        if (! str_starts_with($name, self::TENANT_PREFIX)) {
            return null;
        }

        $withoutPrefix = substr($name, strlen(self::TENANT_PREFIX));
        $id = explode(self::LANE_SEPARATOR, $withoutPrefix)[0];

        // Guaranteed by NAME_PATTERN, which requires at least one digit with no
        // leading zero; checked anyway so this never returns 0 for a string the
        // pattern let through.
        return ctype_digit($id) ? (int) $id : null;
    }

    /**
     * Whether a name is the central queue, with or without a lane.
     */
    public static function isCentral(string $name): bool
    {
        return self::isValid($name) && ! str_starts_with($name, self::TENANT_PREFIX);
    }

    /**
     * The lane suffix for a name, or the empty string.
     *
     * An off-pattern lane is **refused**, not dropped. Dropping it would move
     * the work to a different queue than the caller named and say nothing, which
     * on a platform where a queue name is an isolation boundary is the worst of
     * the three options. Refusing turns a typo into an immediate, named failure
     * at dispatch, which is where it can still be fixed.
     */
    private static function lane(?string $lane): string
    {
        if ($lane === null || $lane === '') {
            return '';
        }

        if (preg_match(self::LANE_PATTERN, $lane) !== 1) {
            throw new RuntimeException(sprintf(
                'Refusing [%s] as a queue lane: a lane is 1 to 32 lowercase letters, digits and hyphens. It '
                .'cannot contain [%s], so it cannot add a second segment to a queue name.',
                $lane,
                self::LANE_SEPARATOR,
            ));
        }

        return self::LANE_SEPARATOR.$lane;
    }

    /**
     * Prove a generated name is still on pattern.
     *
     * Unreachable with a valid tenant id, which is the point: it is the second
     * check `AGENTS.md` rule 21 asks for, and the test for it feeds this class an
     * id that cannot produce a valid name.
     */
    private static function assertValid(string $name): void
    {
        if (! self::isValid($name)) {
            throw new RuntimeException(sprintf(
                'Refusing to use [%s] as a queue name: it is not a name OTS composes. A tenant queue is '
                .'ots-t-<id>, optionally with a lane, and the central queue is %s.',
                $name,
                self::CENTRAL,
            ));
        }
    }
}
