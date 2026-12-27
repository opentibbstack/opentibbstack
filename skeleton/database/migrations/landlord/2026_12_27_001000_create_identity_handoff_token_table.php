<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Identity\HandoffToken;
use OpenTibbStack\Core\Models\Landlord\Identity;

/**
 * Landlord migration: the handoff token from a central host to a practice
 * subdomain (Phase 2 deliverable 3, decision 0024, task T10).
 *
 * Decision 0004 says "Sign-in: once on a central domain, then a token hands off
 * to the tenant subdomain", and its rule for coders says the token "is
 * single-use, short-lived and bound to one user and one tenant". This table is
 * that token.
 *
 * It is a **landlord** table and could not be anything else: it names an identity
 * and a tenant, both of which are landlord rows, and it has to be readable from a
 * practice host, where the tenant's own MySQL account cannot see the landlord
 * database at all (decision 0003).
 *
 * ## What a token is, and what is stored
 *
 * 30 bytes from `random_bytes()`, hex encoded, which is exactly 60 characters.
 * The first 20 are a plain **selector** and the last 40 are hashed.
 *
 * The split is what makes an attempt cost one hash comparison rather than one per
 * live token: the selector finds at most one row, and the verifier is what
 * acceptance depends on. Decision 0021 section 4 made the same call for
 * `identity_passkey.credential_id` and decision 0023 section 1 for a recovery
 * code, and for the same reason — a handle that travels in the clear is not a
 * credential, because it cannot be presented on its own.
 *
 * Hexadecimal rather than the Base32 the other two use, and it is a house-habit
 * choice rather than a security one: Base32 exists in OTS for values a person
 * reads off a screen, and nobody ever sees a handoff token. Every machine-only
 * random value in the platform is already `bin2hex(random_bytes(n))` — the
 * migration-lock owner token, a generated tenant database password, a placeholder
 * subdomain. See `OpenTibbStack\Core\Identity\HandoffCode` for the full argument,
 * including the third copy of a Base32 encoder it avoids.
 *
 * ## Uniqueness and the foreign keys
 *
 * Unique on `selector` **platform-wide**, unlike `identity_recovery_code`'s
 * `(identity_id, selector)`: a recovery code is looked up by identity because the
 * pending session already names one, while a handoff token is the thing that
 * names the identity. 80 random bits make a collision a non-event, and a
 * collision is an insert failure answered as the ordinary refusal.
 *
 * The unique index is declared before the foreign keys, the ordering
 * `identity_tenant`, `identity_totp`, `identity_passkey` and
 * `identity_recovery_code` all give: MySQL requires an index on a referencing
 * column and adds one itself when none covers it. `identity_id` and `tenant_id`
 * each gain the index the foreign key needs, and the `identity_id` one is what the
 * cleanup `DELETE` reads.
 *
 * Both foreign keys restrict on update and on delete, matching the other four
 * identity tables. Task T10 ships a delete path —
 * `OpenTibbStack\Core\Identity\HandoffTokens` sweeps an identity's spent and
 * expired rows on every issue — and it deletes those rows itself, inside the
 * transaction, under the identity lock. A test that gives an identity a token and
 * then deletes the identity row is still refused by the database, which is the
 * point: a cascade must not quietly remove a credential.
 *
 * ## There is no scheduled cleanup, and that is deliberate
 *
 * Dead rows are removed on the write path: every issue deletes that identity's
 * spent and expired rows. There is no scheduler for landlord rows in Phase 2 and
 * a token table is not a log.
 *
 * It loses no audited fact. Both facts worth keeping — that a token was issued,
 * and that it was exchanged — are audit entries, append-only and never pruned. It
 * does cost one question: "was a token issued and never used" cannot be answered
 * from this table once a later issue has swept it, and is answered from the audit
 * log instead, by an `identity.handoff_issued` with no `identity.handoff_exchanged`
 * after it.
 *
 * ## What this table is not protected by
 *
 * `identity_handoff_token` is **not** a protected table in
 * `OpenTibbStack\Core\Database\StatementPolicy`, and there is no narrower MySQL
 * grant until decision 0007's second application account arrives in Phase 4. A
 * hand-written or query-builder `UPDATE` can therefore set `used_at` back to null
 * or push `expires_at` out, and so un-spend or revive a token. Recorded as a gap
 * rather than claimed as a guarantee, exactly as `identity_recovery_code.used_at`,
 * `identities.credential_version`, `identity_totp.last_step` and
 * `identity_passkey.sign_count` are, and `HandoffGapsTest` asserts the gap as a
 * gap.
 *
 * ## Column classification (AGENTS.md rule 10)
 *
 * Decision 0024 section 1 is this table's classification and is what the rest of
 * this block points at.
 *
 *  - id: plain. A surrogate record ID, tier C in decision 0005.
 *  - identity_id: plain. A link between tables, tier C explicitly.
 *  - tenant_id: plain. A link between tables, tier C. Never the practice name
 *    (decision 0015), which appears nowhere on this table.
 *  - selector: plain, justified. The first 20 hex characters of the token: 80
 *    random bits whose only job is to find one row. It is not a credential and
 *    not personal data — it cannot be presented on its own, because acceptance
 *    depends on the 40 characters that are hashed — and random hexadecimal
 *    reveals no plaintext and no name prefix, so AGENTS.md rule 13 is satisfied
 *    by the index over it. `char(20)`, because every selector is exactly 20
 *    characters.
 *  - token_hash: plain, justified, and **never the token**. A digest from the
 *    framework `Hasher`, which is bcrypt here, over the last 40 characters —
 *    stored exactly as `identities.password` and `identity_recovery_code.code_hash`
 *    are. Not reversible, never searched. Never log it, never put it in an
 *    exception message, a URL, a cache key, a queue payload or a committed fixture
 *    (AGENTS.md rule 11); identify a row by `id` and an account by `identity_id`.
 *    `string(255)`, matching `identities.password`.
 *  - browser_handle: plain, justified, and **a secret while the row is live**.
 *    16 bytes of `random_bytes()` as 32 hex characters, naming the practice-host
 *    session that may spend this token. Whoever learns a live handle can bind a
 *    token of their own to that browser, which is the forced sign-in the binding
 *    exists to stop — so it is never logged, never in an exception message, a
 *    URL, a cache key, a queue payload or a committed fixture, and the model
 *    hides it alongside the hash. It is stored in the clear because the
 *    comparison is one `hash_equals` against a value held in a session, and
 *    hashing it would protect nothing a reader of a landlord dump could not
 *    already get around: spending the token also needs the verifier, which is
 *    hashed, and the session itself, which is in Redis under a tenant prefix.
 *    `char(32)`, because every handle is exactly 32 characters. No index, now or
 *    later.
 *  - credential_version: plain. An integer counter, a status flag in tier C
 *    terms: what `identities.credential_version` held when the token was issued,
 *    compared under a lock when it is spent, so that an operator's password
 *    change or factor reset is retroactive across the token's life (decision 0023
 *    section 7). `unsignedBigInteger`, the same width as the column it copies.
 *  - factor_at: plain. A timestamp, tier C. When the second factor passed on the
 *    central host, carried onto the practice session for task T17. Nullable,
 *    because an account can in principle hold a session with no recorded pass and
 *    an insert must not fail over it.
 *  - factor_method: plain, justified. A short slug — `totp`, `passkey`,
 *    `recovery` — naming **which kind** of factor passed and never which
 *    credential, which device or which person. A status flag, tier C. The same
 *    value is already written into `landlord_audit.context`, which is encrypted;
 *    it is plain here because the exchange reads it to plant it on a session, and
 *    it identifies nobody. `string(32)`, nullable on the same terms as factor_at.
 *  - expires_at: plain. A timestamp, tier C. Part of the conditional UPDATE that
 *    spends a token, so an expired token is refused by the database rather than
 *    by a comparison in PHP.
 *  - used_at: plain. A timestamp, tier C. Null means unspent, and it is what makes
 *    a token single use: the spend is an `UPDATE … WHERE id = ? AND used_at IS
 *    NULL AND expires_at > ?` whose affected-row count is checked, so the database
 *    is the arbiter and two concurrent attempts cannot share one token.
 *  - created_at, updated_at: plain. Timestamps, tier C.
 *
 * **There is no `key_ref` column**, unlike `identity_totp` and
 * `identity_passkey`: nothing on this table goes through
 * `OpenTibbStack\Core\Casts\EncryptedText`, so there is no key to name and
 * **nothing here for Phase 3 deliverable 11 to re-wrap**.
 *
 * No index on `token_hash`, now or later (AGENTS.md rule 13), none on
 * `browser_handle`, and none on `used_at` or `expires_at`: a handful of rows per
 * identity give no selectivity, and the cleanup is keyed by `identity_id`.
 *
 * Existing rows: there are none. Nothing wrote a handoff token before this
 * migration, so the table is created empty and no backfill is possible or needed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(HandoffToken::TABLE, function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('identity_id');
            $table->unsignedBigInteger('tenant_id');
            // Exactly 20 characters, always: the first 20 of a 60-character token.
            $table->char('selector', 20);
            // The same width as identities.password, and the same kind of value.
            $table->string('token_hash', 255);
            // Exactly 32 characters, always. A secret while the row is live.
            $table->char('browser_handle', 32);
            // The same width as the column it copies.
            $table->unsignedBigInteger('credential_version');
            $table->timestamp('factor_at')->nullable();
            $table->string('factor_method', 32)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            // Before the foreign keys; see the block above for why the order is
            // load bearing and why this index is platform-wide rather than
            // scoped to an identity.
            $table->unique('selector');

            $table->foreign('identity_id')
                ->references('id')
                ->on(Identity::TABLE)
                ->restrictOnUpdate()
                ->restrictOnDelete();

            // A literal, because the released migration that creates this table
            // names it as one and the tenant model publishes no constant for it.
            // Adding one would change a published model's surface, which needs a
            // proposal (decision 0014).
            $table->foreign('tenant_id')
                ->references('id')
                ->on('tenants')
                ->restrictOnUpdate()
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(HandoffToken::TABLE);
    }
};
