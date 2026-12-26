<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Identity\RecoveryCodeFactor;
use OpenTibbStack\Core\Models\Landlord\Identity;

/**
 * Landlord migration: recovery codes (Phase 2 deliverable 5, decision 0023,
 * task T14).
 *
 * Ten rows per identity, each one a single-use way back in when the
 * authenticator app or the passkey cannot answer. Deliverable 5 names them
 * ("MFA: time-based codes and passkeys … Recovery codes") and the two released
 * factor migrations each say in terms that they are task T14's, and that nothing
 * before it anticipates their shape.
 *
 * ## What a code is, and what is stored
 *
 * 15 bytes from `random_bytes()`, Base32 (RFC 4648) with no padding, which is
 * exactly 24 characters with nothing left over — 120 bits divides by 5, so there
 * is no `=` for a person to mistype. The first 8 characters are a plain
 * **selector** and the last 16 are hashed.
 *
 * The split is what makes an attempt cost one hash comparison rather than one per
 * stored code: the selector finds at most one row, and the verifier is what
 * acceptance depends on. Decision 0021 section 4 made the same call for
 * `identity_passkey.credential_id`, and for the same reason — a handle that
 * travels in the clear is not a credential, because it cannot be presented on its
 * own.
 *
 * ## Uniqueness and the foreign key
 *
 * Unique on `(identity_id, selector)` and **not** on `selector` alone. The
 * identity is always resolved on the server from the pending session before the
 * lookup, so a platform-wide unique index would buy nothing and would turn a
 * 40-bit birthday collision into a creation failure.
 *
 * The composite index is declared before the foreign key, the ordering
 * `identity_tenant`, `identity_totp` and `identity_passkey` all give: MySQL
 * requires an index on a referencing column and adds one itself when none covers
 * it, and `identity_id` is this index's leading column, so no second index is
 * created for nothing to query.
 *
 * The foreign key restricts on update and on delete, matching the other three
 * identity tables. Unlike those three, task T14 does ship a delete path —
 * `ots:reset-identity-factors` and the replacement half of
 * `OpenTibbStack\Core\Identity\RecoveryCodes::create()` — and both delete these
 * rows themselves, inside the transaction, before anything touches the identity
 * row. A test that gives an identity codes and then deletes the identity row is
 * still refused by the database, which is the point: a cascade must not quietly
 * remove a credential.
 *
 * ## What this table is not protected by
 *
 * `identity_recovery_code` is **not** a protected table in
 * `OpenTibbStack\Core\Database\StatementPolicy`, and there is no narrower MySQL
 * grant until decision 0007's second application account arrives in Phase 4. A
 * hand-written or query-builder `UPDATE` can therefore set `used_at` back to null
 * and un-spend a code. Recorded as a gap rather than claimed as a guarantee,
 * exactly as `identity_totp.last_step` and `identity_passkey.sign_count` are, and
 * `RecoveryCodeUseTest` asserts the gap as a gap.
 *
 * ## Column classification (AGENTS.md rule 10)
 *
 * Decision 0023 section 1 is this table's classification and is what the rest of
 * this block points at.
 *
 *  - id: plain. A surrogate record ID, tier C in decision 0005.
 *  - identity_id: plain. A link between tables, tier C explicitly.
 *  - selector: plain, justified. The first 8 Base32 characters of the code: 40
 *    random bits whose only job is to find one row. It is not a credential and
 *    not personal data — it cannot be presented on its own, because acceptance
 *    depends on the 16 characters that are hashed — and random Base32 reveals no
 *    plaintext and no name prefix, so AGENTS.md rule 13 is satisfied by the
 *    index over it. `char(8)`, because every selector is exactly 8 characters.
 *  - code_hash: plain, justified, and **never the code**. A digest from the
 *    framework `Hasher`, which is bcrypt here, over the last 16 characters —
 *    stored exactly as `identities.password` is. Not reversible, never searched,
 *    and a stolen landlord dump holding it yields nothing without an offline
 *    attack on 80 bits of Base32. Encrypting it would protect nothing and would
 *    add a column for Phase 3 deliverable 11 to re-wrap. Never log it, never put
 *    it in an exception message, a URL, a cache key, a queue payload or a
 *    committed fixture (AGENTS.md rule 11); identify a row by `id` and an
 *    account by `identity_id`. `string(255)`, matching `identities.password`.
 *  - used_at: plain. A timestamp, tier C. Null means unused, and it is what makes
 *    a code single-use: the spend is an `UPDATE … WHERE id = ? AND used_at IS
 *    NULL` whose affected-row count is checked, so the database is the arbiter
 *    and two concurrent attempts cannot share one code.
 *  - created_at, updated_at: plain. Timestamps, tier C.
 *
 * **There is no `key_ref` column**, unlike `identity_totp` and
 * `identity_passkey`: nothing on this table goes through
 * `OpenTibbStack\Core\Casts\EncryptedText`, so there is no key to name and
 * **nothing here for Phase 3 deliverable 11 to re-wrap**.
 *
 * No index on `code_hash`, now or later (AGENTS.md rule 13), and none on
 * `used_at`: ten rows per identity give no selectivity.
 *
 * Existing rows: there are none. Nothing wrote a recovery code before this
 * migration, so the table is created empty and no backfill is possible or
 * needed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(RecoveryCodeFactor::TABLE, function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('identity_id');
            // Exactly 8 characters, always: the first 8 of a 24-character code.
            $table->char('selector', 8);
            // The same width as identities.password, and the same kind of value.
            $table->string('code_hash', 255);
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            // Before the foreign key; see the block above for why the order is
            // load bearing and why identity_id gains no index of its own.
            $table->unique(['identity_id', 'selector']);

            $table->foreign('identity_id')
                ->references('id')
                ->on(Identity::TABLE)
                ->restrictOnUpdate()
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(RecoveryCodeFactor::TABLE);
    }
};
