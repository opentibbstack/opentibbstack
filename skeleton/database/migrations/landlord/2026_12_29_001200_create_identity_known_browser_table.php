<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Identity\HandoffCode;
use OpenTibbStack\Core\Identity\KnownBrowser;
use OpenTibbStack\Core\Models\Landlord\Identity;

/**
 * Landlord migration: the browsers an account has signed in from (Phase 2
 * deliverable 14, decision 0027, task T18).
 *
 * This table exists for one reason. A stranger who knows nothing but somebody's
 * address can fill that address's shared password wait ladder and keep it full.
 * The worst that does is make the address wait — a wait is all this release has
 * — but a wait is still somebody unable to start work. A browser that has
 * **completed** a sign-in for this account gets a password ladder of its own, and
 * a row here is what proves it did.
 *
 * It is central data: it names an identity, which is a landlord row, and the
 * allowance is asked on the central sign-in host where no practice is current
 * (decision 0003).
 *
 * ## One handle, several accounts
 *
 * A practice computer is shared, so a handle is not a person. One cookie value
 * may carry rows for several identities, and the unique index is on the pair. Two
 * people at one machine therefore never share a ladder, and neither can clear the
 * other's.
 *
 * The identity side of the pair is first, because every query this table serves
 * names an identity: the allowance lookup asks for one pair, the two operator
 * commands ask for one identity, and the prune asks for one identity ordered by
 * `last_seen_at`. A `(handle, identity_id)` index would serve none of them from
 * its left-most column. `identity_id` therefore gains no index of its own — the
 * unique index is already prefixed by it — and the foreign key is declared after
 * it so MySQL adopts that index rather than creating a second.
 *
 * ## Column classification (AGENTS.md rule 10)
 *
 *  - id: plain. A surrogate record id, tier C in decision 0005. It is also what
 *    `OpenTibbStack\Core\Identity\AttemptCounter` keys this browser's ladder by,
 *    deliberately: the handle is a secret and a secret may not go in a cache key
 *    (AGENTS.md rule 11), while a row id is the handle decision 0016 says to
 *    identify things with.
 *  - identity_id: plain. A record id, tier C. `restrictOnDelete` like every other
 *    child of `identities`, so the parent cannot go while rows point at it.
 *  - handle: plain, **justified**. It is 16 bytes from `random_bytes()`, hex, 32
 *    characters — `OpenTibbStack\Core\Identity\HandoffCode`'s browser-handle
 *    shape, reused rather than copied. It is not personal data and says nothing
 *    about a person; it is a **secret while its rows are live**, on exactly the
 *    terms decision 0024 section 3 sets for `identity_handoff_token.browser_handle`,
 *    so it is hidden from every array and JSON form of the model, never logged,
 *    never in an exception message, a URL, a cache key, a queue payload or a
 *    committed fixture. Encrypting it would protect nothing a reader of a
 *    landlord dump could not already get around — the allowance it carries is a
 *    separate rate-limit ladder and nothing more — and would put a value behind a
 *    cast Phase 3 would then have to re-wrap for no gain.
 *  - last_seen_at: plain. A timestamp, tier C. It is also the expiry: 90 days from
 *    it, enforced in the query by
 *    `OpenTibbStack\Core\Identity\KnownBrowsers`, because there is no scheduler
 *    for landlord rows in Phase 2 and a row past its day is simply a row nothing
 *    matches.
 *  - created_at, updated_at: plain. Timestamps, tier C.
 *
 * Nothing here is nullable. A row with no `last_seen_at` could not be aged out,
 * and the landlord connection runs in strict mode, so a NOT NULL column with no
 * default refuses the insert rather than inventing a value.
 *
 * No index on `handle` alone, now or later (AGENTS.md rule 13), and none on
 * `last_seen_at`: at most ten rows per identity give no selectivity, and the one
 * query that reads a handle without an identity — "has this cookie value got any
 * live row at all" — is served by nothing more selective than the unique index's
 * second column, which is the price of keeping the identity first.
 *
 * No `key_ref` column, and nothing for Phase 3 deliverable 11 to re-wrap, because
 * nothing on this table goes through `OpenTibbStack\Core\Casts\EncryptedText`.
 *
 * Existing rows: there are none. Nothing remembered a browser before this
 * migration, so the table is created empty and no backfill is possible or needed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(KnownBrowser::TABLE, function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('identity_id');
            // Exactly 32 characters, always: 16 random bytes, hex encoded.
            $table->char('handle', HandoffCode::HANDLE_LENGTH);
            $table->timestamp('last_seen_at');
            $table->timestamps();

            // Before the foreign key; see the block above for why the order is
            // load bearing and why identity_id gains no index of its own.
            $table->unique(['identity_id', 'handle']);

            $table->foreign('identity_id')
                ->references('id')
                ->on(Identity::TABLE)
                ->restrictOnUpdate()
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(KnownBrowser::TABLE);
    }
};
