<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Models\Landlord\Identity;
use OpenTibbStack\Core\Models\Landlord\IdentityTenant;

/**
 * Landlord migration: identity memberships (Phase 2 deliverable 1,
 * decisions 0004 and 0008, task T1).
 *
 * One row per identity per tenant: this person belongs to that practice. One
 * identity can hold many of these, which is what "one login, access set per
 * tenant" means (decision 0004). The row records that access exists and when it
 * was granted. It does not record what the access permits: roles and permissions
 * are held in each tenant's own database (decision 0018), and a role assignment
 * there carries the central identity id with no foreign key back across the
 * database boundary.
 *
 * A separate migration from the identities table rather than a second
 * `Schema::create` in the same file, because this table's foreign keys mean the
 * two have an order. The migrator sorts by filename, so the order is visible in
 * the folder listing instead of hidden inside one `up()`.
 *
 * ## What is deliberately not here
 *
 * Per-tenant suspension is task T15 (deliverable 11): a suspended membership is
 * a membership that exists and admits nothing, so it is a column on this row
 * rather than a deleted row, and T15 adds it in its own migration. Nothing here
 * marks a default or last-used tenant either; the tenant picker is deliverable 4
 * and may or may not want one.
 *
 * Nothing reads a membership in task T1 — there is no sign-in, no handoff token
 * and no admission check — and nothing writes one. The task that grants the
 * first membership resolves both ids on the server, never from input (AGENTS.md
 * rule 17), and audits the write (AGENTS.md rule 18).
 *
 * ## Uniqueness
 *
 * One identity belongs to one tenant once. The unique index over the pair is
 * what makes that true concurrently and without the application having to be
 * right, in the same spirit as the three unique columns on the tenants table.
 *
 * ## Foreign keys, and why both restrict
 *
 * Both sides live in the landlord database, so both are real foreign keys. No
 * foreign key ever crosses a database boundary, and none ever will: that is the
 * reason role assignments hold a bare identity id.
 *
 * Both restrict on delete. Task T1 ships no delete path for either side, so the
 * rule is a statement about a path that does not exist yet, and it should fail
 * closed: a later task that wants to remove an identity or a tenant has to deal
 * with its memberships explicitly and audit what it did, rather than discovering
 * that a cascade quietly removed the record of who had access.
 *
 * For the tenant side that is decision 0008 read precisely. No code path deletes
 * a tenant database automatically, and deletion is a manual, two-person, logged
 * step after export and a grace period — so a tenant row can eventually be
 * deleted, by a human, through the Phase 8 procedure. Restrict means that
 * procedure stops at the memberships, which is the right place for it to stop:
 * what happens to the record of who had access to a practice's records is a
 * question Phase 8 must answer in writing, not one a cascade should answer
 * silently.
 *
 * This is the opposite of the choice the landlord audit table makes, and
 * deliberately so. That table carries no foreign keys at all, because an audit
 * entry has to survive its subject. A membership is live state rather than
 * history: it must not outlive its tenant unnoticed, so it takes the foreign key
 * the audit table refuses.
 *
 * One consequence worth knowing before a test is written: a test that gives a
 * tenant a membership and then deletes the tenant row will be refused by the
 * database. The real-tenant test harness drops databases and MySQL accounts and
 * does not delete landlord rows, so nothing cleans memberships for it.
 *
 * ## Column classification (AGENTS.md rule 10)
 *
 *  - id: plain. A surrogate record ID, tier C in decision 0005. A membership is
 *    the subject of an audit entry and `subject_id` is a record id, which is why
 *    the row has a key of its own rather than a composite one.
 *  - identity_id: plain. A link between tables, tier C explicitly.
 *  - tenant_id: plain. A link between tables, tier C explicitly.
 *  - created_at, updated_at: plain. Timestamps, tier C. "When did this person
 *    get access here" is an audit question the row can answer without reading
 *    the log.
 *
 * No column here holds personal data, and no index reveals any: both indexed
 * columns are record ids (AGENTS.md rule 13).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(IdentityTenant::TABLE, function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('identity_id');
            $table->unsignedBigInteger('tenant_id');
            $table->timestamps();

            // Declared before the foreign keys, and that order is load bearing.
            // MySQL requires an index on a referencing column and creates one
            // itself when none exists. With this index already in place,
            // `identity_id` is covered as the leftmost column of the pair and
            // gains no index of its own; `tenant_id` has no usable prefix and so
            // gets the one MySQL adds. Declaring the foreign keys first would
            // leave a redundant single-column index on `identity_id` that
            // nothing queries.
            $table->unique(['identity_id', 'tenant_id']);

            $table->foreign('identity_id')
                ->references('id')
                ->on(Identity::TABLE)
                ->restrictOnUpdate()
                ->restrictOnDelete();

            // The tenants table is named as a literal because the released
            // migration that creates it names it as one, and the tenant model
            // publishes no constant for it. Adding one would change a published
            // model's surface, which needs a proposal (decision 0014).
            $table->foreign('tenant_id')
                ->references('id')
                ->on('tenants')
                ->restrictOnUpdate()
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(IdentityTenant::TABLE);
    }
};
