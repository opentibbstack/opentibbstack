<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Models\Tenant\Role;

/**
 * Tenant migration: which permissions each role holds (Phase 2 deliverable 6,
 * decision 0018, task T4).
 *
 * Decision 0018 left one question to this task: "Whether a role's permission set
 * is a column or a third table is decided in the T4 plan." It is a third table,
 * and Max confirmed it. The alternative was a JSON column on `roles`.
 *
 * ## Why a table and not a JSON set
 *
 *  - **The database can enforce the grant.** `UNIQUE (role_id, permission)` makes
 *    seeding and copy-from-base idempotent and a double grant impossible. MySQL
 *    cannot enforce uniqueness *within* a JSON array — a multi-valued index
 *    enforces uniqueness across rows, not inside one document — so the JSON
 *    shape could only promise this in model code.
 *  - **Concurrency.** A JSON set is read-modify-write of the whole document, so
 *    two admins editing one role in parallel silently lose one edit. A grant row
 *    is an INSERT or a DELETE, row-granular, with no lost update.
 *  - **Audit (rule 18).** A permission change audits as "this grant was added or
 *    removed", with `subject_id` a record id. A JSON set would make the subject
 *    the whole role and push a before-and-after set into the encrypted context.
 *  - **Phase 4 field-level deny** goes "inside the same role model and the same
 *    cached resolution" (decision 0018). A deny scope is a column on a grant; on
 *    a JSON set it would be a nested object with no constraint on it at all.
 *  - **The reverse question is SQL.** "Which roles hold `core.roles.manage`" is a
 *    `WHERE permission = ?` rather than `JSON_CONTAINS` over every row.
 *
 * The grant rows deliberately get **no model class**. The published tenant
 * models are `Role` and `RoleAssignment` and nothing else (Max, task T4), so this
 * table is reached through `Role` and through
 * `OpenTibbStack\Core\Access\RoleGrants`, which is the one door core opens on it.
 *
 * ## The permission column is ASCII, and that is load-bearing
 *
 * `OpenTibbStack\Core\Contracts\Permission` checks a name in **bytes**: no `/u`
 * modifier, `strlen()` rather than `mb_strlen()`, and its own docblock says why —
 * "the 120 here is the same 120 as the column that will store a grant, with no
 * encoding in between to disagree about". A `utf8mb4 VARCHAR(120)` would hold 120
 * *characters*, up to 480 bytes, and the two limits would disagree. An ASCII
 * column makes characters and bytes the same thing, and the grammar
 * (`[a-z0-9.-]`, lowercase only, no whitespace) is pure ASCII by construction.
 *
 * `ascii_bin` rather than a case-insensitive collation: the grammar already
 * refuses an uppercase byte, so folding could only hide a name that should never
 * have been stored.
 *
 * The length is `Permission::MAX_LENGTH` as a literal `120`, not as a reference
 * to the constant. A migration is a historical record of a schema change and one
 * that calls live code changes meaning when that code changes. The two are held
 * together by a test instead: `TenantRolesSchemaTest` asserts that the constant
 * still equals this column's length.
 *
 * ## What the database enforces here, and what it cannot
 *
 * It enforces that a role holds a permission at most once, that a grant names a
 * role that exists in **this** tenant, and that the grants of a deleted role go
 * with it. It cannot enforce that `permission` is a name the installed code
 * offers, because the registry is code and not rows: that is checked on write by
 * `RoleGrants::assertRegistered()` and, on read, by `RoleGrants::namesFor()`,
 * which drops a name the registry no longer knows so the gate denies rather than
 * resolving an unknown grant optimistically.
 *
 * ## Indexes
 *
 * One unique key, `(role_id, permission)`. Its leftmost prefix is `role_id`,
 * which is the only read Phase 2 makes ("the grants of these roles"), so there is
 * no separate index on `role_id` and MySQL uses the unique index to satisfy the
 * foreign key. There is deliberately **no** index on `permission` alone: nothing
 * in Phase 2 asks "which roles hold X", and the phase that ships that screen can
 * add one deliberately. A permission name is a code constant, so AGENTS.md
 * rule 13 does not forbid an index on it.
 *
 * ## Column classification (AGENTS.md rule 10)
 *
 *  - id: plain. A surrogate record ID, tier C. It is the audit subject of a
 *    future grant change.
 *  - role_id: plain. A record id, tier C.
 *  - permission: plain, justified. A code constant from the registry, byte
 *    identical in every tenant and published in `CorePermissions.php`. Encrypting
 *    a value the repository already prints protects nothing, and it would make
 *    the unique key impossible.
 *  - created_at, updated_at: plain. Timestamps, tier C.
 *
 * ## No write path
 *
 * Nothing in task T4 inserts a grant. Seeding the built-in roles is task T5, and
 * it needs something this task does not give it: `CreateTenant` seeds while the
 * tenant is still `suspended`, where the write gate refuses every statement but
 * a read and the schema maintenance window permits an INSERT only into the
 * migrator's own table. Widening that for seeding is proposal 0005, which task
 * T4 reported and did not build.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Role::TABLE_PERMISSIONS, function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id')
                ->constrained(Role::TABLE)
                ->cascadeOnDelete()
                ->restrictOnUpdate();
            // 120 bytes, as Permission::MAX_LENGTH, as a literal. See above.
            $table->string('permission', 120)
                ->charset('ascii')
                ->collation('ascii_bin');
            $table->timestamps();

            $table->unique(['role_id', 'permission']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Role::TABLE_PERMISSIONS);
    }
};
