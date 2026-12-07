<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\Support\TenantMigrationFixture;

/*
 * The one tenant migration the T3a tests run (Phase 1 task T3a).
 *
 * It lives here and not in `database/migrations/tenant/`, which is empty and
 * stays empty: T3a ships the command that runs tenant migrations, not a
 * migration. A fixture in the real folder would be a released migration, and a
 * test that wrote one there and deleted it afterwards would leave a stray
 * migration behind whenever a run died. See
 * {@see Tests\Support\TenantMigrationFixture} for how the path is swapped.
 *
 * Nothing about the migration itself is special, which is the point: the
 * command has to run a real migration through the real path.
 *
 * No connection is named here (`AGENTS.md` rule 5). The command pins the tenant
 * connection; a migration that chose its own would run against the wrong
 * database.
 *
 * The table holds one opaque string written by the test. No personal or
 * clinical data, ever, not even made up (`AGENTS.md` rule 11).
 */

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(TenantMigrationFixture::TABLE, function (Blueprint $table): void {
            $table->id();
            $table->string(TenantMigrationFixture::COLUMN, 191);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TenantMigrationFixture::TABLE);
    }
};
