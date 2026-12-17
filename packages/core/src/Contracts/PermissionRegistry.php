<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Contracts;

use OpenTibbStack\Core\Exceptions\DuplicatePermission;
use OpenTibbStack\Core\Exceptions\PermissionNameRefused;
use OpenTibbStack\Core\Exceptions\PermissionOwnerMismatch;
use OpenTibbStack\Core\Exceptions\PermissionRegistrySealed;
use OpenTibbStack\Core\Exceptions\UnknownPermission;

/**
 * The set of permissions the installed code offers (Phase 2 deliverable 9,
 * task T3).
 *
 * Resolve this from the container. The implementation is
 * `OpenTibbStack\Core\Access\PermissionCatalogue`, which is internal: what core
 * itself offers is core's business, and a caller that could build the catalogue
 * could build a different one.
 *
 * ## What it answers, and what it refuses to answer
 *
 * It answers "does this permission exist", "list all", "list by group" and "list
 * the groups". It answers **nothing** about a role, a user, a tenant or a grant.
 * Decision 0018 splits the subsystem that way on purpose: the registry is a
 * property of the installed code, while who holds what is per tenant, in the
 * tenant database, resolved and cached by code that tasks T4 and T5 build on top
 * of this.
 *
 * So there is no database here, no cache, no current tenant and no current user.
 * That is what lets Phase 2's CI check — "A route with no declared permission is
 * refused, and CI fails if such a route exists" — resolve a route's declared
 * permission with no database and no tenant, which the accepted proposal behind
 * decision 0018 names as the reason the registry is code at all.
 *
 * ## Fail closed
 *
 * has() is false for an unknown name **and** for a malformed one, and never
 * throws: the gate (task T7) calls it on every request, and an exception on that
 * path invites a catch that swallows into an allow. get() throws instead,
 * because a caller asking for the object has already decided the name is one it
 * ships.
 *
 * ## Sealed on first read
 *
 * The first read freezes the set. A register() after that throws
 * `PermissionRegistrySealed`, because a registry that can grow after a gate has
 * already answered gives two answers in one request, which is how a late
 * registration widens access.
 *
 * A **refused** registration is worse than a late one and is treated as such:
 * the catalogue is left unusable rather than half-built, and every later call
 * rethrows the refusal. Half a module's permissions is a permission set nobody
 * reviewed.
 *
 * Published surface: an application or a module names this contract (decision
 * 0014 section 2). Changing its signature needs a proposal (`AGENTS.md`
 * section 10).
 */
interface PermissionRegistry
{
    /**
     * Add everything one provider offers.
     *
     * This is how a module adds its permissions without core being edited
     * (MASTERPLAN Phase 6 deliverable 1). Core's own provider is registered by
     * the catalogue itself, before anything else.
     *
     * @throws PermissionNameRefused when the provider's owner does not match the
     *                               segment grammar.
     * @throws PermissionOwnerMismatch when the provider claims the reserved
     *                                 owner `core`, or offers a permission whose
     *                                 first segment is not its own owner.
     * @throws DuplicatePermission when a name is already registered, by this
     *                             provider or another.
     * @throws PermissionRegistrySealed when the set has already been read.
     */
    public function register(ProvidesPermissions $provider): void;

    /**
     * Whether a permission with this name exists.
     *
     * False for an unknown name and for a malformed one. Never throws.
     *
     * @param  string  $name  Possibly untrusted input: a route attribute, a
     *                        manifest entry or a console argument.
     */
    public function has(string $name): bool;

    /**
     * The permission with this name.
     *
     * @throws UnknownPermission when no permission has that name, malformed or
     *                           simply absent.
     */
    public function get(string $name): Permission;

    /**
     * Every permission, sorted by name.
     *
     * @return list<Permission>
     */
    public function all(): array;

    /**
     * Every permission in one group, sorted by name.
     *
     * A group is the first two segments of a name, for example `core.roles`. An
     * unknown or malformed group gives an empty list rather than a throw: a
     * screen listing a group that a disabled module owns shows nothing, which is
     * the behaviour Phase 6 wants.
     *
     * @return list<Permission>
     */
    public function inGroup(string $group): array;

    /**
     * Every group that holds at least one permission, sorted and deduplicated.
     *
     * @return list<string>
     */
    public function groups(): array;
}
