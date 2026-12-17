<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Access;

use OpenTibbStack\Core\Contracts\Permission;
use OpenTibbStack\Core\Contracts\PermissionRegistry;
use OpenTibbStack\Core\Contracts\ProvidesPermissions;
use OpenTibbStack\Core\Exceptions\DuplicatePermission;
use OpenTibbStack\Core\Exceptions\PermissionOwnerMismatch;
use OpenTibbStack\Core\Exceptions\PermissionRegistrySealed;
use OpenTibbStack\Core\Exceptions\UnknownPermission;
use RuntimeException;

/**
 * The permission registry (Phase 2 deliverable 9, task T3).
 *
 * One singleton, bound in `CoreServiceProvider` and reached through the
 * `PermissionRegistry` contract. See that contract for what this answers and,
 * more importantly, what it refuses to answer: no grant, no role, no user, no
 * tenant, no database and no cache.
 *
 * ## Core's provider is the one this class builds
 *
 * The constructor registers `CorePermissions` itself, before anything else can
 * register. That is how the reserved owner `core` is enforced: the privileged
 * provider is the object this class constructed, so a module returning `core`
 * from owner() is refused even though its string matches. Identity is never a
 * string a module could copy.
 *
 * ## Three states, and the reason for each
 *
 * **Open.** Providers may register. This is a service provider's window.
 *
 * **Sealed**, from the first read. A later register() is refused with
 * `PermissionRegistrySealed` and the registry stays usable: a set that grew
 * while the application was answering would give two answers in one request, but
 * a working application should not go down because something added to it late.
 *
 * **Unusable**, from a refused registration. The refusal is kept and rethrown by
 * every later call, so a half-registered module cannot be read as though it were
 * whole. Nothing is mutated before a provider has passed every check either: the
 * new names are staged in a local array and committed in one assignment, so even
 * a caller that somehow swallowed the refusal would find nothing partial.
 *
 * Internal (decision 0014 section 3): the contract is the public surface.
 */
final class PermissionCatalogue implements PermissionRegistry
{
    /**
     * Every registered permission, keyed by name.
     *
     * @var array<string, Permission>
     */
    private array $permissions = [];

    /**
     * Whether the set has been read, and is therefore closed to registration.
     */
    private bool $sealed = false;

    /**
     * The refusal that made this registry unusable, if one did.
     */
    private ?RuntimeException $broken = null;

    public function __construct()
    {
        // Core's own provider, built here rather than passed in: see the class
        // docblock. A refusal from this call is a bug in core's own list and is
        // allowed to propagate as one.
        $this->ingest(new CorePermissions);
    }

    public function register(ProvidesPermissions $provider): void
    {
        $this->assertUsable();

        if ($this->sealed) {
            throw new PermissionRegistrySealed;
        }

        $owner = $provider->owner();

        if ($owner === CorePermissions::OWNER) {
            throw $this->breakWith(PermissionOwnerMismatch::reservedOwner($owner));
        }

        $this->ingest($provider);
    }

    public function has(string $name): bool
    {
        $this->assertUsable();
        $this->sealed = true;

        return array_key_exists($name, $this->permissions);
    }

    public function get(string $name): Permission
    {
        $this->assertUsable();
        $this->sealed = true;

        return $this->permissions[$name] ?? throw UnknownPermission::named($name);
    }

    /**
     * @return list<Permission>
     */
    public function all(): array
    {
        $this->assertUsable();
        $this->sealed = true;

        $permissions = $this->permissions;

        // Sorted by name, so a caller, a screen and a test all see one order,
        // and so a provider's own ordering carries nothing.
        ksort($permissions);

        return array_values($permissions);
    }

    /**
     * @return list<Permission>
     */
    public function inGroup(string $group): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn (Permission $permission): bool => $permission->group() === $group,
        ));
    }

    /**
     * @return list<string>
     */
    public function groups(): array
    {
        $groups = array_map(
            static fn (Permission $permission): string => $permission->group(),
            $this->all(),
        );

        $groups = array_values(array_unique($groups));

        sort($groups);

        return $groups;
    }

    /**
     * Take everything one provider offers, or refuse the lot.
     *
     * The owner's grammar is checked first, because every later check reads it:
     * an owner that is not a legal segment could never match a permission's
     * first segment, and reporting that as a mismatch would send a module author
     * looking at their names instead of at their owner.
     *
     * @throws RuntimeException one of the refusals the contract names. Every one
     *                          of them leaves this registry unusable.
     */
    private function ingest(ProvidesPermissions $provider): void
    {
        $owner = $provider->owner();

        try {
            Permission::assertOwner($owner);
        } catch (RuntimeException $refusal) {
            throw $this->breakWith($refusal);
        }

        $staged = $this->permissions;

        foreach ($provider->permissions() as $permission) {
            if ($permission->owner() !== $owner) {
                throw $this->breakWith(PermissionOwnerMismatch::outsideOwner($permission->name, $owner));
            }

            if (array_key_exists($permission->name, $staged)) {
                throw $this->breakWith(DuplicatePermission::named($permission->name));
            }

            $staged[$permission->name] = $permission;
        }

        $this->permissions = $staged;
    }

    /**
     * Record a refusal and hand it back to be thrown.
     *
     * Returned rather than thrown so that the caller's `throw` keeps the stack
     * frame of the check that failed.
     */
    private function breakWith(RuntimeException $refusal): RuntimeException
    {
        $this->broken = $refusal;

        return $refusal;
    }

    /**
     * Rethrow the refusal that broke this registry, if one did.
     */
    private function assertUsable(): void
    {
        if ($this->broken !== null) {
            throw $this->broken;
        }
    }
}
