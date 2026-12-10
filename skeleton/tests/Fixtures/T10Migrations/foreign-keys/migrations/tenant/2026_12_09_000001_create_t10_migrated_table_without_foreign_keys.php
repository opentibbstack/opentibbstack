<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\Support\T10MigrationFixtures;

/*
 * A migration that turns the foreign key checks off around its schema change
 * (Phase 1 task T10).
 *
 * `Schema::withoutForeignKeyConstraints()` sends `SET FOREIGN_KEY_CHECKS=0;` and
 * `SET FOREIGN_KEY_CHECKS=1;` through the connection, and their verb is the one
 * the write gate's `Other` bucket refuses. The gate permits those two statements
 * by their exact strings inside the maintenance window, so this migration runs
 * for a tenant whose state refuses every other write — which is what a tenant
 * being created needs, because its row is still `suspended` while its schema is
 * built.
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
        Schema::withoutForeignKeyConstraints(function (): void {
            Schema::create(T10MigrationFixtures::TABLE, function (Blueprint $table): void {
                $table->id();
                $table->string(T10MigrationFixtures::COLUMN, 191)->default('');
            });
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(T10MigrationFixtures::TABLE);
    }
};
