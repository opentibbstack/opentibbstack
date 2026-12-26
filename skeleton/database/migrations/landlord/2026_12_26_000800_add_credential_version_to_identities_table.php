<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Models\Landlord\Identity;

/**
 * Landlord migration: the credential version on the central identity (Phase 2
 * deliverable 5, decision 0023 section 7, task T14).
 *
 * One counter, raised whenever an operator changes or removes this account's
 * credentials. `OpenTibbStack\Core\Identity\PendingSecondFactor` records the
 * value it saw when the password was accepted, and every step that shows or
 * stores a factor secret, creates or spends a recovery code, or completes a
 * sign-in refuses when the two no longer agree.
 *
 * ## Why taking the password away was not enough
 *
 * A pending second-factor session is good for ten minutes
 * (`PendingSecondFactor::WINDOW_SECONDS`). During those ten minutes somebody who
 * learned the old password can still enrol a factor, create recovery codes or
 * ask to finish signing in — so an operator who has just reset the account has
 * not yet taken it back. Nulling `password` closes the next sign-in and does
 * nothing about the session already standing. This column is what makes the
 * change retroactive across the window.
 *
 * ## It is raised in SQL, never from a loaded value
 *
 * Decision 0023 section 6: every writer raises it with the query builder's
 * `increment()` over this column name, inside a transaction that has already
 * locked the identity row. A read-modify-write would lose a concurrent raise,
 * which is the one thing this counter must not do.
 *
 * ## What this column is not protected by
 *
 * `identities` is **not** a protected table in
 * `OpenTibbStack\Core\Database\StatementPolicy`, and there is no narrower MySQL
 * grant until decision 0007's second application account arrives in Phase 4. A
 * hand-written or query-builder `UPDATE` can therefore set this counter
 * backwards and revive a stale pending session. That is recorded as a gap rather
 * than claimed as a guarantee, in the same spirit as the account-type set-once
 * gap on this table and the `last_step` gap on `identity_totp`, and
 * `CredentialVersionTest` asserts the gap as a gap.
 *
 * ## Column classification (AGENTS.md rule 10)
 *
 *  - credential_version: plain, justified. A monotonic counter, tier C in
 *    decision 0005 in the same class as a status flag — and the same class as
 *    `identity_totp.last_step` and `identity_passkey.sign_count`, which the two
 *    released factor migrations classify that way. It says nothing about the
 *    person, nothing about any credential's content and nothing about how many
 *    credentials exist; it only says how many times an operator has changed
 *    them. Safe in a log line, an exception message and a committed fixture.
 *
 * NOT NULL with a default of 1, which is also what makes this migration need no
 * backfill statement: every existing row gets the value as the column is added,
 * and the first raise takes it to 2. Unsigned, because a version is never
 * negative.
 *
 * No index, now or later: the value is only ever read by primary key, in the
 * same statement that locks the row it is on. It holds no personal data, so
 * AGENTS.md rule 13 would not forbid one; there is simply no query for it.
 *
 * ## Sessions that are already pending when this runs
 *
 * They hold no version at all, and a session that cannot say which version it
 * saw is refused — fail closed, one answer for every cause. So a person who
 * typed their password in the ten minutes before this migration ran finds the
 * enrol screen, the factor POSTs, the recovery POSTs and the Continue POST all
 * answering as they answer a stranger, and signs in again. That is one re-typed
 * password inside one ten-minute window per deployment, and it is the direction
 * to fail in: treating a missing version as a match would leave the window this
 * column exists to close open for every session that predates it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table(Identity::TABLE, function (Blueprint $table) {
            $table->unsignedBigInteger('credential_version')->default(1)->after('password');
        });
    }

    public function down(): void
    {
        Schema::table(Identity::TABLE, function (Blueprint $table) {
            $table->dropColumn('credential_version');
        });
    }
};
