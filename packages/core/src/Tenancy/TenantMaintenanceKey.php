<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

/**
 * The token {@see TenantWriteGate::during()} takes, naming the job for which a
 * tenant whose state refuses writes accepts any statement at all (decision
 * 0008, task T10; decision 0019, task T5).
 *
 * There are two named constructors and no public general one, so a caller
 * cannot assemble a purpose of its own — the purpose is one of the two values
 * this class names, and a third needs a decision and a diff here. That is
 * friction, not security: the real guard
 * is that only the classes on one allow-list may name this type at all, which
 * `skeleton/tests/Architecture/TenantMaintenanceAllowlistTest.php` asserts by
 * scanning the source. Whoever adds a caller has to change that test, which puts
 * the question in front of a reviewer — the same arrangement the statement
 * policy's own bypass key has, under its own allow-list test.
 *
 * **Two purposes, two disjoint windows** (decision 0019). The purpose a key
 * carries decides what the gate permits inside it, and the two sets do not
 * overlap: the schema window permits a reviewed migration's DDL and the
 * migrator's own bookkeeping and **no** INSERT into a role table, while the
 * seeding window permits a plain INSERT into `roles` and `role_permissions` and
 * **no** DDL at all. So neither purpose can be used to do the other's job, and
 * widening one does not widen the other.
 *
 * **What the schema window means.** It lets a reviewed tenant migration create,
 * alter, rename or drop schema inside a tenant whose state refuses every other
 * write — a suspended tenant being created, or a read-only tenant being brought
 * up to date. It is platform maintenance on a practice's database while that
 * practice cannot write to it, so what runs inside it is only as safe as the
 * migration being run.
 *
 * A key is never an off-switch. Inside the schema window the gate still refuses UPDATE,
 * every verb it does not name, a multi-statement string, an INSERT whose target
 * is any table but the migrator's own — a schema-qualified `migrations.x` is
 * read as `migrations.x` and is therefore a different table (task T11) — and
 * every DELETE but the plain
 * single-table form against that table — a multi-table DELETE names its targets
 * before `FROM` and is refused whatever `FROM` says. Inside the seeding window
 * it refuses everything but one plain INSERT into one of two named tables, DDL
 * included. The statement policy still runs in front of the gate in both, so the
 * audit log stays append-only. See {@see TenantWriteGate}.
 *
 * Internal (decision 0014 section 3). Deliberately a class rather than an enum:
 * an enum in `Core\Enums` would be published surface, and a purpose is read by
 * exactly one class.
 */
final readonly class TenantMaintenanceKey
{
    /**
     * The purpose of the schema window, as the gate reads it.
     *
     * A string constant rather than an enum, for the reason the class docblock
     * gives: an enum in `Core\Enums` would be published surface, and these two
     * values are read by exactly one class.
     */
    public const string PURPOSE_SCHEMA = 'schema';

    /**
     * The purpose of the seeding window (decision 0019).
     */
    public const string PURPOSE_SEED = 'seed';

    private function __construct(public string $purpose) {}

    /**
     * For {@see TenantMigrations}, which runs the tenant migrations inside one
     * tenant's database — including a tenant that is still `suspended` because
     * it is being created, and a `read-only` tenant that
     * `ots:migrate-tenants` covers by default.
     */
    public static function forTenantSchema(): self
    {
        return new self(self::PURPOSE_SCHEMA);
    }

    /**
     * For {@see SeedTenantDefaults}, which writes a new practice's built-in
     * roles and their permission grants inside `CreateTenant` step 7, while the
     * tenant is still `suspended` (decision 0019, MASTERPLAN Phase 2
     * deliverable 15).
     *
     * The window it opens permits **one verb**, a plain INSERT, into **two
     * tables**, `roles` and `role_permissions`. Not `role_assignments`: seeding
     * creates the roles and their permissions and no users, which is what the
     * Phase 2 acceptance check asks for, so the assignments table has no
     * business being writable here. The table list lives in
     * {@see TenantWriteGate}; growing it needs a new decision.
     */
    public static function forTenantSeed(): self
    {
        return new self(self::PURPOSE_SEED);
    }
}
