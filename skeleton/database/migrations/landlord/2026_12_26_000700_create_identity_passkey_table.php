<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Identity\PasskeyFactor;
use OpenTibbStack\Core\Models\Landlord\Identity;

/**
 * Landlord migration: passkey credentials (Phase 2 deliverable 5, decisions 0016
 * and 0021, task T13).
 *
 * Many rows per identity, capped at ten by the service rather than by this
 * schema. Unlike `identity_totp` there is no pending state: a row exists only
 * after a registration ceremony has been verified, so every row counts as
 * enrolled.
 *
 * ## What is deliberately not here
 *
 * **No `aaguid`.** An AAGUID identifies an authenticator model and means nothing
 * without a FIDO metadata service, which decision 0021 section 5 keeps switched
 * off. With `attestation: none` the client zeroes it at the source anyway, so the
 * column could only ever hold sixteen zero bytes.
 *
 * **No user-verification column.** `userVerification` is `preferred`, the server
 * does not require the flag, and it does not record it (decision 0021 section 5).
 * A later step-up requirement is task T17's and brings its own migration.
 *
 * **No recovery codes and no `disabled_at`.** Recovery codes and an operator
 * reset are task T14. Nothing here anticipates their shape (AGENTS.md rule 1).
 *
 * **No failed-attempt counter.** That belongs to login protection, deliverable
 * 14, task T18.
 *
 * ## Uniqueness, and what it buys
 *
 * `credential_id` is unique across the whole table, not per identity. The
 * specification treats a credential id as identifying one credential, and a
 * platform-wide unique index is what makes a cross-account replay impossible
 * without the application having to be right: a credential registered to one
 * account cannot be registered to another, and the refusal comes from the
 * database.
 *
 * `identity_id` carries a plain index, declared before the foreign key so that
 * MySQL — which requires an index on a referencing column and adds one itself
 * when none exists — does not leave a second index nothing queries. The same
 * ordering reason `identity_tenant` and `identity_totp` give.
 *
 * ## Foreign key
 *
 * Restricts on update and on delete, matching the other two identity tables: task
 * T13 ships no delete path for either side, so the rule is a statement about a
 * path that does not exist yet and it fails closed. A later task that removes an
 * identity has to deal with its credentials explicitly rather than discovering
 * that a cascade quietly removed one.
 *
 * A test that gives an identity a passkey and then deletes the identity row will
 * be refused by the database.
 *
 * ## What this table is not protected by
 *
 * `identity_passkey` is **not** a protected table in
 * `OpenTibbStack\Core\Database\StatementPolicy`, and there is no narrower MySQL
 * grant until decision 0007's second application account arrives in Phase 4. A
 * hand-written or query-builder `UPDATE` can therefore set `sign_count`
 * backwards, which would un-spend a signature counter. That is recorded as a gap
 * rather than claimed as a guarantee, exactly as `identity_totp.last_step` is,
 * and `PasskeyCounterTest` asserts the gap as a gap.
 *
 * ## Column classification (AGENTS.md rule 10)
 *
 * Decision 0021 section 4 is this table's classification and is what the rest of
 * this block points at. It is deliberately uneven, and the unevenness is the
 * interesting part: the key is plain and the label is encrypted.
 *
 *  - id: plain. A surrogate record ID, tier C in decision 0005.
 *  - identity_id: plain. A link between tables, tier C explicitly.
 *  - credential_id: plain, justified. A random handle the authenticator chose. It
 *    travels in the clear in every `allowCredentials` list the server sends, and
 *    it is useless without the private key, which never leaves the authenticator.
 *    `varbinary(1023)` because the WebAuthn specification fixes the maximum
 *    credential-id length at 1023 bytes, and `varbinary` rather than `varchar`
 *    because it is bytes and a collation has no business touching it. The unique
 *    index is 1023 bytes, inside InnoDB's 3072-byte index-prefix limit, so it
 *    covers the whole value and needs no prefix — which AGENTS.md rule 13 would
 *    forbid in any case. Random bytes reveal no plaintext and no name prefix, so
 *    rule 13 is satisfied.
 *  - public_key: plain, justified. A COSE-encoded **public** key. Encrypting it
 *    protects nothing: it is public by construction, is never searched, and a
 *    stolen landlord dump holding it cannot produce a signature. AGENTS.md rule
 *    12 governs key material that grants access, and this grants none. `blob`
 *    rather than `text` for the same reason as the column above: it is bytes.
 *  - label: **encrypted**, not searchable. User-entered free text about somebody's
 *    own device, so it can carry a person's name or a practice's. Stored through
 *    `OpenTibbStack\Core\Casts\EncryptedText` with no hashed index; nothing
 *    searches it. Never log it, never put it in an exception message, a URL, a
 *    cache key, a queue payload or a committed fixture (AGENTS.md rule 11). It is
 *    the only reason this table has a key reference, and Phase 3 deliverable 11
 *    re-wraps it onto the platform key.
 *  - key_ref: plain, nullable. The *name* of the key that wrote `label`, never
 *    key material (AGENTS.md rule 12, decision 0016), so a landlord dump gains
 *    nothing from it. Null means the application encrypter's key, which until
 *    Phase 3 deliverable 1 is `APP_KEY`. A reference this version of OTS cannot
 *    resolve fails closed in the cast, with no fallback.
 *  - transports: plain, justified. A device class — `internal`, `usb`, `nfc`,
 *    `ble`, `hybrid` — stored only so the next ceremony can hint the browser. It
 *    says nothing about a person. Nullable because an authenticator need not
 *    report any. One short string rather than a second table, because it is only
 *    ever handed back to the browser.
 *  - sign_count: plain. A counter, tier C in the same class as a status flag. It
 *    says nothing about a person and it is what makes a cloned authenticator
 *    detectable. NOT NULL with a default of zero, because zero is what an
 *    authenticator that does not count reports.
 *  - last_used_at: plain. A timestamp, tier C. Null until the credential is first
 *    used at sign-in.
 *  - created_at, updated_at: plain. Timestamps, tier C.
 *
 * No index on `label`, now or later (AGENTS.md rule 13), and none on
 * `transports`, `sign_count` or `last_used_at`: nothing in Phase 2 queries by any
 * of them, and a handful of rows per practice give no selectivity.
 *
 * Existing rows: there are none. Nothing wrote a passkey before this migration,
 * so the table is created empty and no backfill is possible or needed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(PasskeyFactor::TABLE, function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('identity_id');
            // 1023 bytes is the specification's maximum for a credential id.
            $table->binary('credential_id', length: 1023, fixed: false);
            $table->binary('public_key');
            $table->text('label');
            $table->char('key_ref', 32)->nullable();
            $table->string('transports', 64)->nullable();
            $table->unsignedBigInteger('sign_count')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            // Before the foreign key; see the block above for why the order is
            // load bearing.
            $table->index('identity_id');
            $table->unique('credential_id');

            $table->foreign('identity_id')
                ->references('id')
                ->on(Identity::TABLE)
                ->restrictOnUpdate()
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(PasskeyFactor::TABLE);
    }
};
