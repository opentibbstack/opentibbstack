<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\T10MigrationFixtures;

/*
 * A migration that writes data as well as schema (Phase 1 task T10).
 *
 * The UPDATE is the point. A schema change is what the write gate's maintenance
 * window exists for; an UPDATE is not, and is refused inside it — so this
 * migration succeeds on an active tenant, which the gate never restricts, and is
 * refused on a read-only one. That is the asymmetry
 * tests/Feature/TenantWriteGateTest.php asserts.
 *
 * No connection is named (`AGENTS.md` rule 5). `TenantMigrations` runs this
 * inside `Migrator::usingConnection()`, which makes the tenant connection the
 * default for the duration, so `Schema::` and `DB::` both reach the tenant's own
 * database.
 *
 * The table holds one opaque string. No personal or clinical data, ever, not
 * even made up (`AGENTS.md` rule 11).
 */

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(T10MigrationFixtures::TABLE, function (Blueprint $table): void {
            $table->id();
            $table->string(T10MigrationFixtures::COLUMN, 191)->default('');
        });

        // A backfill over a table that is still empty: zero rows change, and the
        // UPDATE still reaches the connection, which is what is being decided.
        DB::table(T10MigrationFixtures::TABLE)
            ->update([T10MigrationFixtures::COLUMN => T10MigrationFixtures::BACKFILLED]);
    }

    public function down(): void
    {
        Schema::dropIfExists(T10MigrationFixtures::TABLE);
    }
};
