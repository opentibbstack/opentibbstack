<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Access;

use OpenTibbStack\Core\Contracts\Permission;
use OpenTibbStack\Core\Contracts\ProvidesPermissions;

/**
 * The permissions the framework core offers (Phase 2 deliverable 9, task T3).
 *
 * Exactly four, approved by Max as part of task T3, and `CorePermissionsTest`
 * pins the list so that adding a fifth is a visible diff rather than a quiet
 * widening. The list is code, not data, for the reason `ReservedSubdomains`
 * gives: no migration is involved, so a later task adds an entry by editing this
 * class, and no deployment's database can hold a shorter list than another's.
 *
 * ## Why these four, and only these four
 *
 * They are the two subjects Phase 2 itself already builds screens and writers
 * for:
 *
 *  - roles, from deliverables 6, 7 and 8 — roles stored per tenant, the three
 *    built-in ones, and a custom role made by copying a base role;
 *  - memberships, from deliverable 1 and deliverable 11 — who belongs to this
 *    practice, which task T2b already writes through
 *    `ots:add-identity-membership`, and per-tenant suspension.
 *
 * Each subject is split `view` and `manage` because deny-by-default (deliverable
 * 10) only means something if reading and changing are separately grantable: a
 * role that may see who has access is not thereby a role that may hand access
 * out.
 *
 * **Deliberately absent**, and each one needs Max's approval in the task that
 * ships its surface: `core.identities.*` (the central identity screens, task
 * T9), `core.impersonation.start` (deliverable 12, task T16), `core.audit.view`
 * (Phase 4 deliverable 7) and `core.settings.manage` (Phase 5 deliverable 6).
 * MASTERPLAN names no permission string anywhere, so a name invented here would
 * be an invented requirement (`AGENTS.md` rule 3).
 *
 * ## Nothing is granted by this file
 *
 * Declaring a permission is not granting it. No role holds any of these until
 * task T5 seeds the built-in roles, and nothing checks them until task T7 wires
 * the gate. A permission that exists and is held by nobody denies everybody,
 * which is the correct state for a registry that ships before its roles.
 *
 * Internal (decision 0014 section 3): what core offers is core's business, and
 * the `PermissionRegistry` contract is the surface a caller reads it through.
 */
final class CorePermissions implements ProvidesPermissions
{
    /**
     * The owner segment every permission in this package carries.
     *
     * Reserved: `PermissionCatalogue` refuses any other provider that claims it,
     * and identifies this one by having constructed it rather than by comparing
     * this string.
     */
    public const string OWNER = 'core';

    public function owner(): string
    {
        return self::OWNER;
    }

    /**
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return [
            Permission::named(
                'core.roles.view',
                'See this practice\'s roles and the permissions each one holds.',
            ),
            Permission::named(
                'core.roles.manage',
                'Create, copy and change this practice\'s roles, and delete a custom one.',
            ),
            Permission::named(
                'core.memberships.view',
                'See who has access to this practice.',
            ),
            Permission::named(
                'core.memberships.manage',
                'Give a person access to this practice, change their access, or take it away.',
            ),
        ];
    }
}
