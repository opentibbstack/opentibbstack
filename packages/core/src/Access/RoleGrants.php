<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Access;

use Closure;
use OpenTibbStack\Core\Contracts\PermissionRegistry;
use OpenTibbStack\Core\Exceptions\UnknownPermission;
use OpenTibbStack\Core\Models\Tenant\Role;

/**
 * The one door on a role's permission grants (Phase 2 deliverable 6,
 * decision 0018, task T4).
 *
 * The grants are rows in `role_permissions` and have no model of their own: the
 * published tenant models are `Role` and `RoleAssignment` and nothing else. So
 * one class reads them, one class will validate every write of them, and both
 * halves are here.
 *
 * ## Two directions, both fail closed
 *
 * **On write**, {@see assertRegistered()} refuses a name the registry does not
 * offer, before a row exists. Task T4 ships no writer — seeding is task T5 — so
 * this method has no caller yet and is the specification that caller
 * implements, inside the same transaction as the insert.
 *
 * **On read**, {@see namesFor()} returns only names the installed code still
 * offers. A stored name the registry no longer knows — a module uninstalled, a
 * permission renamed in a later release, a row written by hand — is **dropped**.
 * The gate then denies, which is the only safe direction: resolving an unknown
 * grant optimistically would turn a removed permission into a wildcard.
 *
 * The row itself is left alone. Deleting rows on a read path would make a
 * temporarily disabled module lose its grants permanently, so the dead grant is
 * reported instead and an operator decides.
 *
 * ## The report is once per process, per role and name
 *
 * A dead grant is a fact about the installation, not about the request that
 * noticed it. Reporting it on every read would put one line per role per request
 * into the log for as long as the row exists, which is how a real signal becomes
 * noise nobody reads. So each `(role id, permission)` pair is reported once by
 * this instance, and the container holds one instance (`CoreServiceProvider`
 * binds it as a singleton), which makes "once per instance" and "once per
 * process" the same statement for every caller that goes through the container.
 *
 * ## Ids and permission names only, never a role name
 *
 * A role name is plain and may hold a person's name, so Max's rule for Phase 2
 * is that it never reaches a log line, an exception message, an audit entry or a
 * context bag. Nothing here reads `roles.name` at all: the report carries the
 * role id and the permission, and the permission is sanitised through
 * `UnknownPermission` first, because a stored name can be arbitrary bytes if a
 * row was written by hand.
 *
 * ## Reporting is injected, not reached for
 *
 * The reporter is a closure rather than the `Log` facade, so the filter can be
 * tested with no application booted and so the one place that decides what a
 * dead grant looks like in a log is the service provider. `CoreServiceProvider`
 * binds it to `Log::warning`.
 *
 * ## It never seals the registry early
 *
 * The permission registry seals itself on its first read, so that a module
 * cannot register after a gate has already answered (task T3). This class holds
 * the registry but reads it only inside {@see assertRegistered()} and
 * {@see filter()}, both of which need a tenant's grant rows to exist. Nothing
 * here is called while service providers are registering or booting, so
 * resolving or constructing this class cannot seal the registry earlier than it
 * would be sealed anyway: construction touches it not at all, and `has()` is the
 * only method ever called on it.
 *
 * Internal (decision 0014 section 3): the models are the published surface, and
 * `Role::grantedPermissionNames()` is the door an application reads grants
 * through.
 */
final class RoleGrants
{
    /**
     * The `(role id, permission)` pairs this instance has already reported as
     * dead, so that each is reported once rather than once per read.
     *
     * @var array<string, true>
     */
    private array $reported = [];

    /**
     * The reporter is handed a message and a context of ids and permission
     * names, never a role name. The class docblock says why it is injected
     * rather than reached for.
     *
     * @param  Closure(string, array<string, int|string|null>): void  $report
     */
    public function __construct(
        private readonly PermissionRegistry $registry,
        private readonly Closure $report,
    ) {}

    /**
     * Accept a permission name for storage, or refuse it.
     *
     * The check every writer of a grant row owes, in the transaction that writes
     * the row. `has()` is false for an unknown name and for a malformed one and
     * never throws, so a name that fails the grammar is refused here exactly as
     * an unregistered one is.
     *
     * @param  string  $name  Possibly untrusted input: a console argument, a form
     *                        field or a module manifest entry.
     *
     * @throws UnknownPermission when the installed code offers no such
     *                           permission. The exception carries the name
     *                           sanitised and nothing else — no role, no tenant.
     */
    public function assertRegistered(string $name): void
    {
        if (! $this->registry->has($name)) {
            throw UnknownPermission::named($name);
        }
    }

    /**
     * The permissions this role holds, as names the installed code offers.
     *
     * Read through the role's own connection, so no tenant database, connection
     * name, credential or table prefix is named here (AGENTS.md rule 5): a role
     * loaded for the current tenant reads that tenant's grants, and there is no
     * other way to reach them.
     *
     * Sorted by the database, so a caller, a screen and a test all see one
     * order.
     *
     * @return list<string>
     */
    public function namesFor(Role $role): array
    {
        $stored = $role->getConnection()
            ->table(Role::TABLE_PERMISSIONS)
            ->where('role_id', $role->getKey())
            ->orderBy('permission')
            ->pluck('permission')
            ->all();

        return $this->filter(
            // array_values, because the keys a collection hands back are the
            // list's own and the filter takes a list. A name that is not a
            // string cannot be a registered permission and is dropped by the
            // filter like any other name the registry does not know.
            array_values(array_map(
                static fn (mixed $name): string => is_string($name) ? $name : '',
                $stored,
            )),
            self::roleKey($role),
        );
    }

    /**
     * Keep the stored names the registry still knows, and report the rest once.
     *
     * Separated from the read so that the rule can be proved with no database,
     * no tenant and no application: what a dead grant does is a decision, and a
     * decision deserves a test that cannot be flaky.
     *
     * @param  list<string>  $stored  Names as the rows hold them. Possibly
     *                                arbitrary bytes: a row can be written by
     *                                hand.
     * @param  int|string|null  $roleId  The role these came from, for the report.
     * @return list<string>
     */
    public function filter(array $stored, int|string|null $roleId): array
    {
        $offered = [];

        foreach ($stored as $name) {
            if ($this->registry->has($name)) {
                $offered[] = $name;

                continue;
            }

            $this->reportDeadGrant($roleId, $name);
        }

        return $offered;
    }

    /**
     * Say once that a role holds a permission the installed code does not offer.
     *
     * @param  string  $name  Sanitised before it is reported: a stored name can be
     *                        arbitrary bytes, and this value reaches a log file.
     */
    private function reportDeadGrant(int|string|null $roleId, string $name): void
    {
        $safe = UnknownPermission::named($name)->sanitizedName();

        $key = $roleId.'|'.$safe;

        if (array_key_exists($key, $this->reported)) {
            return;
        }

        $this->reported[$key] = true;

        ($this->report)(
            'A role holds a permission the installed code does not offer. It is ignored, so the permission is '
            .'denied; the row is left alone, because a disabled module must not lose its grants permanently.',
            [
                'role_id' => $roleId,
                'permission' => $safe,
            ],
        );
    }

    /**
     * The role's key, narrowed to what a context bag can carry.
     *
     * The shape `Identity` and `AuditEntry` both use: `getKey()` is `mixed`, and
     * a log context takes a scalar.
     */
    private static function roleKey(Role $role): int|string|null
    {
        $key = $role->getKey();

        return is_int($key) || is_string($key) ? $key : null;
    }
}
