<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;

/**
 * Landlord migration: the central audit log (AGENTS.md rules 18 to 20,
 * decision 0007, task T-A2).
 *
 * One row per audited platform event: a tenant created, suspended or exited, a
 * landlord migration run, and from Phase 2 a login, a permission change, an
 * impersonation and a break-glass access. Reads and writes of patient data are
 * audited inside each tenant's own database, which is Phase 4; this table is
 * the central half.
 *
 * Rows are written through `OpenTibbStack\Core\Contracts\WritesAudit` and are
 * never changed afterwards. `OpenTibbStack\Core\Database\StatementPolicy`
 * refuses anything but a plain `SELECT` or `INSERT` on this table, including
 * under a bypass, which is why this migration runs inside the
 * landlord-migrations purpose: even the `CREATE` below names a protected table.
 *
 * ## No foreign keys, no timestamps
 *
 * `tenant_id` and `actor_id` carry no foreign key. An audit entry has to
 * survive its subject: a tenant may be deleted one day, after export and a
 * grace period (decision 0008), and a cascade would delete the history of that
 * deletion while a restrict would block it.
 *
 * There are no `created_at` and `updated_at` columns. `occurred_at` is the one
 * time an entry has, in UTC with microsecond precision so that two entries in
 * the same second still have an order; `updated_at` would describe something
 * that cannot happen.
 *
 * ## Which key wrote a row
 *
 * Decision 0016. Encrypted columns here are read under the key named by that
 * row's `key_ref`: null is the application key, which until Phase 3 is
 * `APP_KEY`. Phase 3 writes new rows under the platform key and keeps `APP_KEY`
 * as a read key, so the table holds rows under more than one reference at once
 * and each row says which it needs.
 *
 * No audit column is ever re-wrapped. Re-encrypting a stored row means
 * `UPDATE`, which this table refuses under every bypass purpose, so the data
 * migration that re-wraps `tenants.db_password` and `tenants.name` in Phase 3
 * deliberately does not touch this table. A key reference the running code
 * cannot resolve fails closed in the cast rather than falling back to the
 * application key.
 *
 * ## Not hash-chained yet
 *
 * Decision 0007 requires the audit trail to be hash-chained. Chaining needs the
 * framework encryption service, which is Phase 3 deliverable 2, so Phase 1 rows
 * are unchained and so are Phase 2's. Phase 4 adds the chain columns in its own
 * migration with a genesis row, and verification covers rows from the genesis
 * forward. The gap is recorded as a MASTERPLAN open item rather than hidden
 * here.
 *
 * ## Column classification (AGENTS.md rule 10)
 *
 *  - id: plain. A surrogate record ID, tier C in decision 0005.
 *  - occurred_at: plain. A service date, tier C explicitly. Indexed, because
 *    every audit query is "what happened between these two times".
 *  - action: plain. A developer-written action name such as `tenant.created`.
 *    No personal data by construction, and indexed because the audit viewer
 *    filters on it.
 *  - actor_type: plain. A status flag, tier C explicitly: `cli`, `system` or
 *    `user`.
 *  - actor_id: plain. A record ID (tier C), null for an actor that is not an
 *    OTS account. Indexed: "everything this account did" is the second query
 *    anyone asks.
 *  - actor_label: encrypted, not searchable, NOT NULL. An operating-system
 *    account or an account label, which is a person's name often enough that
 *    the schema cannot tell (decision 0016). NOT NULL because an entry with no
 *    actor answers none of the questions the audit log exists to answer; where
 *    the system cannot name one it stores `unknown` rather than nothing. No
 *    index, now or later: that would need its own proposal under decision 0006,
 *    and an index on it would fall under rule 13.
 *  - tenant_id: plain. A link between tables, tier C. Null for a
 *    platform-level action. Indexed, because a tenant's own history is a
 *    supported query.
 *  - subject_type: plain. A short slug naming a kind of thing, such as
 *    `tenant`. Not a class name, so renaming a class is not a data migration.
 *  - subject_id: plain. A record ID, tier C. A string rather than an integer
 *    because later subjects have string keys, and a column that changes type
 *    is a data migration. Not indexed in Phase 1: nothing queries by subject
 *    until the audit viewer in Phase 4, which adds the index it needs.
 *  - reason: encrypted, not searchable, nullable. Free text a human typed —
 *    why a tenant was suspended, why break-glass access was taken — so it can
 *    hold anything, including clinical detail. Null where the action requires
 *    no reason; decision 0008 is what makes one required for a tenant state
 *    change, and task T11 enforces it.
 *  - context: encrypted, not searchable, NOT NULL. A small JSON document of
 *    scalars describing the action, validated by
 *    `OpenTibbStack\Core\Audit\AuditContext` before it is stored. NOT NULL
 *    because an action with nothing to add stores an empty document, which is
 *    a fact, where null would be an absence somebody would later have to
 *    interpret.
 *  - ip: encrypted, not searchable, nullable. The address a request came from.
 *    Decision 0007 requires it on an entry; it identifies a household or a
 *    practice, so it is treated as personal data rather than as metadata. Null
 *    for a console or scheduled action, which comes from no address at all —
 *    the alternative, a placeholder string, would be a value that looks like an
 *    address and is not.
 *  - key_ref: plain. The *name* of the key that wrote this row's encrypted
 *    columns, never key material (AGENTS.md rule 12), so a landlord dump gains
 *    nothing from it. Null means the application key. Not indexed: it is read
 *    per row while decrypting that row, and never searched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(AuditEntry::TABLE, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->dateTime('occurred_at', 6)->index();
            $table->string('action', 64)->index();
            $table->string('actor_type', 8);
            $table->unsignedBigInteger('actor_id')->nullable()->index();
            $table->text('actor_label');
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->string('subject_type', 64);
            $table->string('subject_id', 190)->nullable();
            $table->text('reason')->nullable();
            $table->text('context');
            $table->text('ip')->nullable();
            $table->string('key_ref', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(AuditEntry::TABLE);
    }
};
