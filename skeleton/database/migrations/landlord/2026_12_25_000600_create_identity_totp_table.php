<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Identity\TotpFactor;
use OpenTibbStack\Core\Models\Landlord\Identity;

/**
 * Landlord migration: the time-based second factor (Phase 2 deliverable 5,
 * decisions 0016 and 0020, task T12).
 *
 * One row per identity, holding the shared secret, whether enrolment was
 * finished, and the last time step a code was accepted at.
 *
 * ## Why a table and not four columns on `identities`
 *
 * The released identities migration says each MFA task "adds its own columns in
 * its own migration", and this is its own migration — but the columns are not on
 * that table, and the reasons were put to Max before this was built:
 *
 *  - a factor is a lifecycle with its own timestamps, and four mostly-null
 *    columns on `identities` would be a null-heavy block that task T13 then
 *    repeats for passkeys, which are many-per-identity and need a table in any
 *    case;
 *  - removing a factor becomes deleting a row rather than nulling four columns,
 *    which is the difference between "this account has no second factor" and
 *    "this account has a second factor that is empty";
 *  - `identities` does not grow a column per factor type.
 *
 * ## What is deliberately not here
 *
 * **Recovery codes.** They are named by deliverable 5 and are task T14, with MFA
 * enforcement, which is also the task that first calls `Auth::login()`. Nothing
 * here anticipates their shape (AGENTS.md rule 1).
 *
 * No `disabled_at`, no failed-attempt counter and no "last used at". The first is
 * a disenrolment path no Phase 2 deliverable asks for; the second belongs to
 * login protection, deliverable 14, task T18; and the third is answerable from
 * `last_step` multiplied by the period, which is the same fact stored once.
 *
 * ## Uniqueness and the foreign key
 *
 * One identity holds one time-based factor, and the unique index over
 * `identity_id` is what makes that true concurrently without the application
 * having to be right.
 *
 * The foreign key restricts on delete and on update, matching `identity_tenant`
 * and for the same reason: task T12 ships no delete path for either side, so the
 * rule is a statement about a path that does not exist yet and it should fail
 * closed. A later task that removes an identity has to deal with its factors
 * explicitly rather than discovering that a cascade quietly removed a credential.
 *
 * One consequence worth knowing before a test is written: a test that gives an
 * identity a factor and then deletes the identity row will be refused by the
 * database.
 *
 * ## What this table is not protected by
 *
 * `identity_totp` is **not** a protected table in
 * `OpenTibbStack\Core\Database\StatementPolicy`, and there is no narrower MySQL
 * grant until decision 0007's second application account arrives in Phase 4. A
 * hand-written or query-builder `UPDATE` can therefore set `last_step`
 * backwards, which would un-spend a code. That is recorded as a gap rather than
 * claimed as a guarantee, in the same spirit as the account-type set-once gap,
 * and `TotpReplayTest` asserts the gap as a gap.
 *
 * ## Column classification (AGENTS.md rule 10)
 *
 *  - id: plain. A surrogate record ID, tier C in decision 0005.
 *  - identity_id: plain. A link between tables, tier C explicitly.
 *  - secret: **encrypted**, not searchable. Decision 0020 section 1 is this
 *    column's classification. It is a credential and not personal data, and
 *    nothing searches by it, so it is stored through
 *    `OpenTibbStack\Core\Casts\EncryptedText` with no hashed index — treated as
 *    tier A even though a shared secret is in no tier at all. There is no plain
 *    interim: decision 0017's interim for `identities.email` is not a precedent
 *    and says so in terms, and a plain secret would mean one landlord dump
 *    yields a working second factor for every staff account on the platform.
 *    Never log it, never put it in an exception message, a URL, a cache key, a
 *    queue payload or a committed fixture (AGENTS.md rule 11). `text` rather
 *    than `string`: the encrypter's payload is base64 of a JSON envelope and is
 *    comfortably longer than the 32-character plaintext, and this column is
 *    never indexed, so there is no index-length reason to cap it.
 *  - key_ref: plain. The *name* of the key that wrote `secret`, never key
 *    material (AGENTS.md rule 12, decision 0016), so a landlord dump gains
 *    nothing from it. Null means the application encrypter's key, which until
 *    Phase 3 deliverable 1 is `APP_KEY`. A reference this version of OTS cannot
 *    resolve fails closed in the cast, with no fallback. Phase 3 deliverable 11
 *    is what gives it a value.
 *  - confirmed_at: plain. A timestamp, tier C. Null means enrolment is pending:
 *    a secret was shown and no code has confirmed it. Nullable because that is
 *    the state every row starts in.
 *  - last_step: plain. The last accepted RFC 6238 time step. A counter and not a
 *    time, tier C in the same class as a status flag: it says nothing about a
 *    person and it is what makes a code single-use. Nullable because no code has
 *    been accepted when the row is created. Unsigned because a step is
 *    `floor(unixtime / 30)` and is never negative.
 *  - created_at, updated_at: plain. Timestamps, tier C.
 *
 * No index on `secret`, now or later (AGENTS.md rule 13), and no index on
 * `confirmed_at` or `last_step`: nothing in Phase 2 queries by either, and a few
 * rows per practice give no selectivity. The only index is the unique one over a
 * record id.
 *
 * Existing rows: there are none. Nothing wrote a second factor before this
 * migration, so the table is created empty and no backfill is possible or
 * needed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(TotpFactor::TABLE, function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('identity_id');
            $table->text('secret');
            $table->char('key_ref', 32)->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->unsignedBigInteger('last_step')->nullable();
            $table->timestamps();

            // Declared before the foreign key, and that order is load bearing
            // for the reason `identity_tenant` gives: MySQL requires an index on
            // a referencing column and creates one itself when none exists, so
            // declaring the unique index first means `identity_id` is covered
            // and gains no second index that nothing queries.
            $table->unique('identity_id');

            $table->foreign('identity_id')
                ->references('id')
                ->on(Identity::TABLE)
                ->restrictOnUpdate()
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TotpFactor::TABLE);
    }
};
