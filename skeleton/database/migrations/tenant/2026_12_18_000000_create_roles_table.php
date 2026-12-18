<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Models\Tenant\Role;

/**
 * Tenant migration: the roles a practice holds (Phase 2 deliverable 6,
 * decisions 0004 and 0018, task T4).
 *
 * The first tenant migration in the repository. Until now
 * `database/migrations/tenant/` was empty and `TenantMigrations::runFor()` ran
 * against nothing; from here it creates tables inside every tenant database,
 * including the one `CreateTenant` builds while the tenant is still
 * `suspended` — which is why the write gate's schema maintenance window exists,
 * and why this migration is pure DDL and needs no change to it.
 *
 * ## Why roles live here and not in the landlord database
 *
 * Decision 0004: the landlord database holds who someone is and which tenants
 * they belong to; each tenant database holds that person's roles and
 * permissions *for that tenant*. One person holding different roles in two
 * practices is the shape Phase 2's first acceptance check names, and it is this
 * split that makes it true rather than a convention a query could forget.
 *
 * ## What closes the set of permissions, and what does not
 *
 * Nothing in this table. A role's permissions are rows in `role_permissions`,
 * and the permission *names* are a code registry (decision 0018, task T3), not
 * rows: `OpenTibbStack\Core\Access\CorePermissions` is the list, identical in
 * every deployment, reviewable in a diff. The database holds the grant; the
 * installed code holds the vocabulary.
 *
 * ## Built-in roles: the rows are tenant data, the names are code
 *
 * `built_in` marks a row that tenant seeding created (task T5, deliverable 15)
 * and that deletion refuses. It does **not** mean the row still matches the
 * code. A practice created today and one created after a later release can
 * legitimately hold different grants for `Doctor`, because nothing re-seeds an
 * existing tenant and task T4 builds no such path. Whether a later change to a
 * built-in role's permission set should reach existing tenants — a data
 * migration, a resync command, or never, because a practice owns its roles —
 * is an open question for the task that first changes one. It is deliberately
 * not answered here.
 *
 * In Phase 2 a built-in role is **neither renamable nor deletable** (Max, task
 * T4). That is why there is no slug column: `name` plus `built_in = 1` is a
 * stable handle for as long as the name cannot move. A later phase that allows
 * renaming has to add the slug first, and that is a schema change with a
 * decision behind it.
 *
 * ## Column classification (AGENTS.md rule 10)
 *
 *  - id: plain. A surrogate record ID, tier C in decision 0005. It is the handle
 *    a grant row, an assignment row and an audit entry use.
 *  - built_in: plain, justified. A boolean flag about a *role*, not a person: no
 *    name, no identifier, no contact detail, no clinical fact. The same class as
 *    `tenants.state` and `identities.account_type`, both already tier C.
 *  - created_at, updated_at: plain. Timestamps, tier C.
 *  - name: plain, justified, **with a residual stated rather than waved away**.
 *    The three built-in names are code constants. A custom role name is free
 *    text a practice admin types, so a practice could type a person's name into
 *    one ("Dr X's locum"). It is plain because the role picker, the unique key
 *    and the copy-from-base check all need it legible, and an encrypted name
 *    could only be made unique through a Phase 3 hashed index, which would still
 *    not make it listable for a picker. Max accepted the residual for Phase 2
 *    with one standing rule, recorded in the model and proved by
 *    `TenantRoleNameLeakTest`: **a role name never appears in a log line, an
 *    exception message, an audit entry or a context bag — ids only.** It is not
 *    a precedent for any other plain personal-data column (decision 0017's
 *    wording).
 *
 *    One gap is known and is asserted as a gap, not hidden: MySQL puts the
 *    duplicate value into its own `Duplicate entry '...' for key ...` message,
 *    so a `QueryException` from a colliding role name carries the name. No code
 *    in task T4 logs or rethrows that exception, and the writer that lands in
 *    task T5 or T6 owes a catch that replaces it with a refusal carrying ids
 *    only — the shape `DriverDiagnosis` already uses for the provisioning path.
 *
 * ## The collation is named here, not inherited
 *
 * `config/database.php` reads the tenant charset and collation from the
 * environment, so a deployment that set a `_bin` or `_cs` collation would
 * otherwise get a case-sensitive unique index: `Doctor` and `doctor` as two
 * roles in one practice, and a built-in name a custom role could shadow by
 * changing one letter's case. Naming the collation pins the index to the schema,
 * the reason the released identities migration gives for its own. 64 characters
 * at four bytes each is a 256-byte index, far inside InnoDB's 3072-byte prefix
 * limit, so the index covers the whole value and needs no prefix — which rule 13
 * would forbid in any case.
 *
 * ## No default on built_in, and no ENUM anywhere
 *
 * `built_in` is NOT NULL with no default, so the tenant connection's strict mode
 * refuses an insert that omits it rather than typing it for the writer. A MySQL
 * `ENUM` was not used for any column in this task, and the reason is the
 * measurement task T2 recorded against `identities.account_type`: MySQL gives a
 * NOT NULL `ENUM` an implicit default of the first value in its list, so strict
 * mode has nothing to refuse and an omitted column lands as a value nobody
 * wrote. `TenantRolesSchemaTest` measures the refusal here rather than assuming
 * it.
 *
 * ## No write path
 *
 * Task T4 ships this table and its models. Nothing creates, changes or deletes a
 * row: no route, no command, no seeder, no screen. The task that ships the first
 * writer owes an audit entry for every write, through
 * `OpenTibbStack\Core\Contracts\WritesAudit` (AGENTS.md rule 18), and owes it
 * with the role *id* as the subject and no role name anywhere in the entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Role::TABLE, function (Blueprint $table) {
            $table->id();
            $table->string('name', 64)
                ->charset('utf8mb4')
                ->collation('utf8mb4_unicode_ci')
                ->unique();
            // No default: an insert that omits this is refused by strict mode.
            // A row is either one seeding wrote or one a practice made, and
            // guessing on a writer's behalf is how the wrong one becomes
            // undeletable.
            $table->boolean('built_in');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Role::TABLE);
    }
};
