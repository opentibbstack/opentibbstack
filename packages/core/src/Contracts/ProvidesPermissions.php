<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Contracts;

/**
 * Declares the permissions one owner offers (Phase 2 deliverable 9, task T3).
 *
 * Core registers its own permissions through this contract and hands modules the
 * same one, so there is no privileged core shortcut and one code path answers
 * "where did this permission come from". MASTERPLAN makes permissions part of
 * the Phase 6 module contract — "manifest (name, version, required core
 * version), service provider, permissions, landlord and tenant migrations,
 * settings, exit exporter" — and this is the surface that line names.
 *
 * ## Owner
 *
 * owner() names who the permissions belong to, and the catalogue enforces the
 * link rather than trusting it: every permission this provider returns must have
 * owner() as its first segment, or the whole registration is refused. So a
 * provider cannot declare a name under someone else's prefix, by mistake or
 * otherwise, and a permission's first segment can be read as a statement of
 * ownership.
 *
 * `core` is reserved. The catalogue builds core's own provider itself, and any
 * other provider claiming `core` is refused — identity here is which object the
 * catalogue constructed, never a string a module could copy.
 *
 * ## Implementing it
 *
 * Return a list of `Permission` instances. The grammar is validated by
 * `Permission::named()`, so a malformed name throws where it is declared, in the
 * module's own source, rather than surfacing later as a permission nobody holds.
 *
 * permissions() is called once, during registration, and must be pure: no
 * database, no current tenant, no request. The set is a property of the
 * installed code and is identical in every tenant (decision 0018 and the
 * proposal behind it); which of them a *tenant* can actually use is Phase 6's
 * per-tenant enable and disable, applied over the registry and not inside it.
 *
 * Published surface: a module implements this interface (decision 0014
 * section 2). Changing its signature needs a proposal (`AGENTS.md` section 10).
 */
interface ProvidesPermissions
{
    /**
     * Who these permissions belong to: one segment of a permission name.
     *
     * `core` for the framework, and otherwise the module's own slug, for example
     * `patient-index`. Validated against the same grammar as a name segment
     * (`Permission::assertOwner()`), so it is lowercase, starts with a letter,
     * holds only a to z, 0 to 9 and the hyphen, has no hyphen at either end, no
     * two hyphens in a row, and is at most 40 bytes.
     */
    public function owner(): string;

    /**
     * Every permission this owner offers.
     *
     * Order carries nothing: the registry sorts by name. A duplicate name, here
     * or against another provider, refuses the registration.
     *
     * @return list<Permission>
     */
    public function permissions(): array;
}
