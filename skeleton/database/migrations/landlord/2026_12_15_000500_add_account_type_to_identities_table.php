<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Models\Landlord\Identity;

/**
 * Landlord migration: the account type on the central identity (Phase 2
 * deliverable 2, decision 0004, task T2).
 *
 * MASTERPLAN deliverable 2 names four types and no others: "Account types:
 * `platform admin`, `practice user`, `patient`, `third party`. Patient and
 * third-party types are created now but get their screens in Phase 9."
 * Decision 0004 names the same four. This column is where that lives.
 *
 * ## Why the type is here and not on a membership
 *
 * Deliverable 1 lists "account type" beside "tenant memberships" as properties
 * of the one central identity, and decision 0004 says the type decides *how
 * someone signs in*. Sign-in happens on the central domain before any tenant is
 * resolved (deliverable 3), so a per-tenant column could not be read at the
 * moment it is needed. One row per person carries one type, platform-wide.
 *
 * The consequence is worth stating plainly, because it is a real limit rather
 * than an oversight: a person who is a practice user at one practice and a
 * patient at another has no shape in this schema. MASTERPLAN does not allow
 * two types for one identity, and Phase 9 owns patient accounts and puts the
 * patient portal on its own subdomain, so that collision is Phase 9's to
 * answer. Nothing here should be widened to anticipate it (AGENTS.md rule 1).
 *
 * ## What closes the set, and what does not
 *
 * A short string column, exactly as `tenants.state` holds a tenant's lifecycle
 * state. Two halves, and it matters which does which:
 *
 *  - **The database refuses a missing value.** NOT NULL with no default, and
 *    the landlord database runs in strict mode (`config/database.php`), so an
 *    insert that omits the column is refused rather than typed by a default.
 *    Measured on MySQL 8.4 during task T2: omitting this column and omitting
 *    `email` are both refused the same way.
 *  - **The database does not refuse an unknown value.** Any string of 16
 *    characters or fewer is accepted by the column. What closes the set is the
 *    model's cast to `OpenTibbStack\Core\Enums\AccountType`: a value the enum
 *    does not name cannot be written through the model, and a row holding one
 *    fails closed when it is read back. This is weaker than a constraint and is
 *    recorded as a known gap, not as a guarantee. `AccountTypeColumnTest`
 *    proves both halves, including the gap.
 *
 * ## Why not a MySQL ENUM
 *
 * An `ENUM` would have closed the set in the database, and it was built that
 * way first. It was rejected on a measurement: MySQL gives an `ENUM` column
 * declared NOT NULL an implicit default of the first value in its list, so
 * strict mode has nothing to refuse and an insert that omits the column is
 * accepted. Measured on MySQL 8.4 during task T2, against this very table — an
 * omitted account type landed as `platform-admin`, the most privileged of the
 * four. Closing the set against a value nobody can type, at the price of
 * silently granting the highest privilege to a writer that forgets the column,
 * is the wrong trade: the omission is the mistake a real writer makes.
 *
 * The four values are written below as literal strings and not read from
 * `AccountType`. A migration is a historical record of a schema change, and one
 * that calls live code changes meaning when that code changes: a later rename
 * in the enum would rewrite what this migration did. The two are held together
 * by a test instead — `AccountTypeColumnTest` asserts that the longest value
 * the enum names still fits this column.
 *
 * The length is 16 characters, as `tenants.state`, which is the same kind of
 * value. The longest type is `platform-admin` at 14.
 *
 * The first writer (task T2a) resolves the type on the server and states it
 * explicitly, never taking it from input (AGENTS.md rule 17).
 *
 * This is deliberately unlike `password`, which is nullable because a
 * passkey-only account legitimately has none. There is no such thing as a
 * legitimate untyped identity.
 *
 * Existing rows: there are none. The identities table has no writer anywhere in
 * the application — no route, no command, no seeder, no sign-in — so this
 * column is added to an empty table and no backfill is possible or needed.
 *
 * ## The type is set once
 *
 * Changing an account type is not a supported operation in Phase 2. A patient
 * becoming a practice user is a privilege change in substance, and it would need
 * its own audit action, its own re-authentication and a decision about what
 * happens to the records the old type reached. Task T2a's writer therefore
 * treats the type as set-once: it is written with the row and never updated.
 * Nothing in this migration enforces that — MySQL has no such constraint — and
 * nothing in task T2 reads or writes the column at all.
 *
 * ## Column classification (AGENTS.md rule 10)
 *
 *  - account_type: plain, justified. A status flag, tier C explicitly in
 *    decision 0005, in the same class as `tenants.state`. It says how this
 *    account signs in, not who the person is: it carries no name, no
 *    identifier, no contact detail and no clinical fact, and the sign-in path
 *    reads it before any tenant, and therefore any tenant key, exists. Decision
 *    0005 requires a proposal only to add a new *kind* of plain field, and a
 *    status flag is already on the tier C list.
 *
 *    One thing not to pretend away: `account_type = 'patient'` beside a plain
 *    `email` says that this address belongs to a patient of the platform. That
 *    inference comes from the pair, not from this column, and decision 0017
 *    already holds that no phase after Phase 3 is signed off while the email is
 *    clear. Encrypting a status flag would not close it, because the email is
 *    the identifying half. Unlike the email beside it, this value is safe in a
 *    log line, an exception message and a committed fixture (AGENTS.md rule 11).
 *
 * No index. Four values over the whole platform give no selectivity, and
 * nothing in Phase 2 queries by type; `tenants.state` earned its index because
 * tenant iteration reads by state. A later index would be a deliberate change
 * in the phase that has the query, and the column holds no personal data, so
 * AGENTS.md rule 13 does not forbid one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table(Identity::TABLE, function (Blueprint $table) {
            // The four values this column is meant to hold are, as literal
            // strings and in the order OpenTibbStack\Core\Enums\AccountType
            // declares them: platform-admin, practice-user, patient,
            // third-party. The column enforces the length, not the set; see the
            // block above for what does.
            $table->string('account_type', 16)->after('password');
        });
    }

    public function down(): void
    {
        Schema::table(Identity::TABLE, function (Blueprint $table) {
            $table->dropColumn('account_type');
        });
    }
};
