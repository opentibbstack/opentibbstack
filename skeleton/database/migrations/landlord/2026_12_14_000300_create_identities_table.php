<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Models\Landlord\Identity;

/**
 * Landlord migration: the central identity table (Phase 2 deliverable 1,
 * decisions 0004 and 0017, task T1).
 *
 * One row per person, for the whole platform. The landlord database holds who
 * someone is and which tenants they belong to; what they may do inside a tenant
 * is held in that tenant's own database (decision 0004, decision 0018). There is
 * no shadow user row in any tenant database, and a role assignment there carries
 * this row's `id` with no foreign key back across the database boundary.
 *
 * ## What is deliberately not here
 *
 * This table ships a login, a credential and nothing else. The account type is
 * task T2 (deliverable 2), time-based codes T12, passkeys T13, MFA enforcement
 * T14 and central suspension T15, and each adds its own columns in its own
 * migration rather than appearing here as a guess at a shape (AGENTS.md rules 1
 * and 23). The same reasoning the released tenants migration gives for having no
 * key-reference column applies to every one of them.
 *
 * There is no `name`. Decision 0005 puts a person's name in tier B, the
 * encryption service is Phase 3 deliverable 2, and AGENTS.md rule 14 forbids
 * writing a local encrypter early — so a name column could only ship plain, and
 * decision 0017 says in terms that it is not a precedent for any other plain
 * personal-data column. The impersonation banner and the audit actor label use
 * the email address instead. A name column arrives, encrypted, in the phase that
 * owns the encryption service.
 *
 * There is no `remember_token`. Nothing in Phase 2 asks for "remember me" —
 * session security is deliverable 13 — and a long-lived token that survives
 * sign-out is an authentication bypass surface that no deliverable needs. The
 * identity model sets an empty remember-token name, so no guard writes to a
 * column that is not there.
 *
 * There is no `email_verified_at`, no `last_login_at` and no failed-attempt
 * counter. The first is in no Phase 2 deliverable at all; the other two belong to
 * login protection, deliverable 14.
 *
 * ## No write path
 *
 * Task T1 ships this table and its models. Nothing creates, changes or deletes a
 * row: no route, no command, no seeder, no sign-in. The task that ships the
 * first writer owes an audit entry for every write, through
 * `OpenTibbStack\Core\Contracts\WritesAudit` and in the same transaction as the
 * insert (AGENTS.md rule 18). No email address may reach the action name, the
 * subject id or the context of such an entry; the encrypted `actor_label` is the
 * one place an address may be stored (decision 0016, decision 0017).
 *
 * ## The email column
 *
 * Decision 0017 is this column's classification and is what the rest of this
 * block points at. In short: the agreed end state is `encrypted + searchable`,
 * plain with a unique index is what ships through Phase 2, and Phase 3
 * deliverable 11 re-wraps the value onto the platform key and replaces the unique
 * plaintext index with a unique hashed index in a new migration. This one is
 * never edited (AGENTS.md rule 23).
 *
 * The collation is named here rather than inherited. `config/database.php` reads
 * the landlord charset and collation from the environment, so a deployment that
 * sets a `_bin` or `_cs` collation would otherwise get a case-sensitive unique
 * index: two rows where there should be one, and a login that resolves by exact
 * case. Naming it pins the index to the schema. It is not the whole answer —
 * `OpenTibbStack\Core\Identity\EmailAddress` folds the address in the
 * application, because the Phase 3 keyed hash that replaces this index has no
 * collation at all, and whatever Phase 2 folds is what Phase 3 must fold.
 *
 * 254 characters is RFC 5321's limit on a forward path. At four bytes per
 * character the unique index is 1016 bytes, well inside InnoDB's 3072-byte
 * index-prefix limit, so the index covers the whole value and needs no prefix —
 * which rule 13 would forbid in any case.
 *
 * ## Column classification (AGENTS.md rule 10)
 *
 *  - id: plain. A surrogate record ID, tier C in decision 0005. This is the
 *    handle every other table uses: a membership row, a tenant-side role
 *    assignment, `landlord_audit.actor_id`, and the handoff token of
 *    deliverable 3.
 *  - email: encrypted + searchable — but shipped plain, and plain is what this
 *    column holds. Decision 0017 records the end state and names Phase 3 as the
 *    phase that ends the interim, which is what makes a plain tier B column
 *    legitimate rather than unclassified. Treat the value as encrypted data from
 *    now on: never log it, never put it in an exception message, a URL, a cache
 *    key, a queue payload or a committed test fixture, and identify an account by
 *    `id` instead. A duplicate-key violation is reported by row id, never by
 *    address. One unique index on the plaintext, permitted for the duration of
 *    Phase 2 only; no second index, and never a prefix, partial or functional
 *    one.
 *  - password: plain, justified. It holds a hash produced by the framework Hash
 *    facade, never a password. A hash is already irreversible and is never
 *    searched, so encrypting it protects nothing a stolen landlord dump could
 *    otherwise read, and would put a credential behind a cast that Phase 3 would
 *    then have to re-wrap for no gain. It reveals nothing about a person, so it
 *    is not personal data. The model hides it from every array and JSON
 *    representation so it cannot reach output, a log line or an exception
 *    context (AGENTS.md rule 11).
 *  - created_at, updated_at: plain. Timestamps, tier C.
 *
 * `password` is nullable because an account can legitimately have no password:
 * a passkey-only account (task T13) and an account that has been invited but has
 * not set one yet. A null password means unauthenticatable by password, which is
 * the correct answer for both. The landlord connection runs in strict mode, so a
 * NOT NULL column with no default would refuse the insert rather than invent a
 * value — which is right for `state` on the tenants table and wrong here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Identity::TABLE, function (Blueprint $table) {
            $table->id();
            $table->string('email', 254)
                ->charset('utf8mb4')
                ->collation('utf8mb4_unicode_ci')
                ->unique();
            $table->string('password')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Identity::TABLE);
    }
};
