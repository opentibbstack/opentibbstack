<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Identity\HandoffToken;

/**
 * Landlord migration: the absolute deadline's origin travels with a handoff
 * token (Phase 2 deliverable 13, decision 0026 section 3, task T17).
 *
 * A signed-in session may live only so long however busy it is, and that limit is
 * measured from the **central** sign-in. A practice host has no idea when that
 * happened: it was handed a token, not a session. So the token row carries the
 * value, exactly as it already carries `factor_at` and `factor_method`, and
 * `OpenTibbStack\Core\Identity\SignInSession::completeFromHandoff()` plants it on
 * the practice session instead of starting a second clock.
 *
 * ## Why not reuse `factor_at`
 *
 * Because the two have to be allowed to disagree. `factor_at` says when the
 * second factor passed, and task T17 PR B's re-authentication will move it
 * forward; the absolute deadline's origin may never move, or somebody who
 * re-authenticates every eleven hours stays signed in for ever. Two values, two
 * meanings, one row.
 *
 * ## Column classification (AGENTS.md rule 10)
 *
 *  - session_started_at: plain. A timestamp, tier C in decision 0005, in the same
 *    class as `factor_at` two columns above it, which the released handoff
 *    migration classifies exactly that way. It says when a sign-in began and
 *    nothing about the person, nothing about any credential's content and nothing
 *    about a practice. Safe in a log line, an exception message and a committed
 *    fixture.
 *
 * **Nullable**, on the same terms as `factor_at`, and only for rows written
 * before this migration: `HandoffTokens::issue()` refuses to mint a token without
 * the value, so no row this release writes can hold null. A token already in the
 * table when the migration runs is refused at the exchange, before it is spent —
 * never signed in and then ended on the next request, which would burn a
 * single-use token for a session that never worked. That costs a person one
 * re-pressed button inside one 60-second window per deployment.
 *
 * **No index**, now or later. It is read once, off the row the exchange already
 * has in hand, and written once. It holds no personal data, so AGENTS.md rule 13
 * would not forbid one; there is simply no query for it.
 *
 * `after('factor_at')` keeps the three values the token carries across hosts
 * together, which is where a reader looks for them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table(HandoffToken::TABLE, function (Blueprint $table) {
            $table->timestamp('session_started_at')->nullable()->after('factor_at');
        });
    }

    public function down(): void
    {
        Schema::table(HandoffToken::TABLE, function (Blueprint $table) {
            $table->dropColumn('session_started_at');
        });
    }
};
