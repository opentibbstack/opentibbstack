<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

/**
 * The token {@see TenantWriteGate::during()} takes, naming the one job for which
 * a tenant whose state refuses writes accepts any statement at all (decision
 * 0008, task T10).
 *
 * There is one named constructor and no public general one, so a caller cannot
 * assemble a purpose of its own. That is friction, not security: the real guard
 * is that only one class in the repository may name this type at all, which
 * `skeleton/tests/Architecture/TenantMaintenanceAllowlistTest.php` asserts by
 * scanning the source. Whoever adds a second has to change that test, which puts
 * the question in front of a reviewer — the same arrangement the statement
 * policy's own bypass key has, under its own allow-list test.
 *
 * **What the window means.** It lets a reviewed tenant migration create, alter,
 * rename or drop schema inside a tenant whose state refuses every other write —
 * a suspended tenant being created, or a read-only tenant being brought up to
 * date. It is platform maintenance on a practice's database while that practice
 * cannot write to it, so what runs inside it is only as safe as the migration
 * being run.
 *
 * A key is never an off-switch. Inside the window the gate still refuses UPDATE,
 * every verb it does not name, a multi-statement string, an INSERT whose target
 * is any table but the migrator's own — a schema-qualified `migrations.x` is
 * read as `migrations.x` and is therefore a different table (task T11) — and
 * every DELETE but the plain
 * single-table form against that table — a multi-table DELETE names its targets
 * before `FROM` and is refused whatever `FROM` says. The statement policy still
 * runs in front of the gate, so the audit log stays append-only. See
 * {@see TenantWriteGate}.
 *
 * Internal (decision 0014 section 3). Deliberately a class rather than an enum:
 * an enum would be published surface, and there is one purpose to express.
 */
final readonly class TenantMaintenanceKey
{
    private function __construct() {}

    /**
     * For {@see TenantMigrations}, which runs the tenant migrations inside one
     * tenant's database — including a tenant that is still `suspended` because
     * it is being created, and a `read-only` tenant that
     * `ots:migrate-tenants` covers by default.
     */
    public static function forTenantSchema(): self
    {
        return new self;
    }
}
