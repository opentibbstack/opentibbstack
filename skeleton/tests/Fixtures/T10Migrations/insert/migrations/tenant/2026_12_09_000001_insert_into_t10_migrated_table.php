<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\T10MigrationFixtures;

/*
 * A migration that seeds a row into its own table (Phase 1 task T10).
 *
 * Inside the write gate's maintenance window an INSERT is permitted on the
 * migrator's own table and on nothing else, so this is refused on a tenant whose
 * state refuses writes even though it is a migration doing it. The window lets a
 * reviewed migration change schema; it is not a way to write a practice's data
 * while that practice cannot.
 *
 * No connection is named (`AGENTS.md` rule 5): see the sibling backfill fixture.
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
            $table->string(T10MigrationFixtures::COLUMN, 191);
        });

        DB::table(T10MigrationFixtures::TABLE)
            ->insert([T10MigrationFixtures::COLUMN => T10MigrationFixtures::INSERTED]);
    }

    public function down(): void
    {
        Schema::dropIfExists(T10MigrationFixtures::TABLE);
    }
};
