<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Access;

/**
 * The three roles every practice starts with, and what each one may do
 * (MASTERPLAN Phase 2 deliverable 7, decision 0004, task T5).
 *
 * Decision 0004 names them: `Doctor`, `Staff`, `Tenant Admin`. This class is
 * that list, in code rather than in rows, for the reason `CorePermissions`
 * gives for the permission registry: no migration is involved, the list is
 * identical in every deployment, a change to it is a visible diff, and no
 * deployment's database can hold a shorter list than another's.
 * `BuiltInRolesTest` pins both the names and the grants exactly, so a fourth
 * role or a fifth grant has to be reviewed rather than noticed later.
 *
 * ## The grants, and why these
 *
 * Only four permissions exist (`CorePermissions`, pinned by its own exact-list
 * test), and all four are about the two subjects Phase 2 itself builds:
 * this practice's roles, and who has access to it.
 *
 *  - **Tenant Admin** holds all four. It is the role that runs the practice's
 *    own access, which is what deliverables 6 to 8 give it screens for.
 *  - **Doctor** and **Staff** hold `core.memberships.view` and nothing else.
 *    Seeing who works in this practice is the minimum a colleague list needs
 *    and touches no clinical data; everything that would really separate a
 *    doctor from a receptionist is a permission no task has approved, so
 *    inventing one here would be inventing a requirement (`AGENTS.md` rule 3).
 *    Neither may *change* access: deny by default only means something if
 *    reading and changing are separately grantable, which is why each subject
 *    is split `view`/`manage` in the first place.
 *
 * The consequence for Phase 5 deliverable 6 is recorded rather than discovered:
 * a Doctor or a Staff reaches the memberships screen **read-only** and reaches
 * no roles screen at all, so that screen needs a view-without-manage state. It
 * owes one anyway, for a custom role granted `view` without `manage`.
 *
 * ## What a built-in role is, and is not
 *
 * A row seeded from this list carries `built_in = 1`, which in Phase 2 means it
 * can be neither renamed nor deleted (Max, task T4). It does **not** mean the
 * row still matches this file: nothing re-seeds an existing practice, so two
 * practices created either side of a release can legitimately hold different
 * grants for `Doctor`. Whether a later change here should reach existing
 * tenants is the open question the roles migration records, and task T5 does
 * not answer it.
 *
 * Nothing here grants anything. The rows are written by
 * {@see OpenTibbStack\Core\Tenancy\SeedTenantDefaults}, and nothing *checks* a
 * permission until the gate lands. A permission held by nobody denies
 * everybody.
 *
 * Internal (decision 0014 section 3): which roles core ships is core's
 * business, and the published surface is the `Role` model the rows come back
 * as.
 */
final class BuiltInRoles
{
    /**
     * The role that runs a practice's own access.
     *
     * The names are the handle: `roles.name` is unique and a built-in role
     * cannot be renamed, so there is no slug column and these constants are
     * what the seeder, the tests and a later screen all name a row by.
     */
    public const string TENANT_ADMIN = 'Tenant Admin';

    public const string DOCTOR = 'Doctor';

    public const string STAFF = 'Staff';

    private function __construct() {}

    /**
     * Each built-in role, with the permissions it holds.
     *
     * Ordered admin first, then the two clinical roles, and each grant list in
     * the order `CorePermissions` declares its permissions, so the seeder, a
     * screen and a test all read one order. Every name here is checked against
     * the permission registry before a row is written
     * ({@see RoleGrants::assertRegistered()}), so a disagreement between this
     * file and `CorePermissions` stops a tenant being created rather than
     * seeding a grant the installed code does not offer.
     *
     * @return array<string, list<string>>
     */
    public static function definitions(): array
    {
        return [
            self::TENANT_ADMIN => [
                'core.roles.view',
                'core.roles.manage',
                'core.memberships.view',
                'core.memberships.manage',
            ],
            self::DOCTOR => [
                'core.memberships.view',
            ],
            self::STAFF => [
                'core.memberships.view',
            ],
        ];
    }

    /**
     * The three names, in the same order as {@see definitions()}.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(self::definitions());
    }
}
