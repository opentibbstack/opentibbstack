<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Tests\Support\T10MigrationFixtures;

// This file has no namespace, so RuntimeException below needs no use statement.
// Importing a global class from the global namespace is a no-op and raises a
// PHP warning, which the test runner turns into a failure.

/*
 * A migration that runs one statement the test chose (Phase 1 task T10).
 *
 * The window has to decide between several spellings of the same statement —
 * MySQL's single-table DELETE and its two multi-table forms, whose targets sit
 * before `FROM` — and the gate decides each before MySQL sees it. A migration
 * per spelling would mean a provisioned tenant per spelling, so the spelling is
 * the variable and the migration is the constant.
 *
 * No connection is named (`AGENTS.md` rule 5). `TenantMigrations` runs this
 * inside `Migrator::usingConnection()`, which makes the tenant connection the
 * default for the duration.
 *
 * The statements the tests give it name tables and nothing else: no personal or
 * clinical data, ever, not even made up (`AGENTS.md` rule 11).
 */

return new class extends Migration
{
    public function up(): void
    {
        $statement = T10MigrationFixtures::$statement;

        if ($statement === null) {
            // Loudly, rather than as a migration that did nothing: a test that
            // forgot to set the statement would otherwise pass for the wrong
            // reason.
            throw new RuntimeException(
                'The T10 raw-statement fixture was run with no statement set. See Tests\Support\T10MigrationFixtures.',
            );
        }

        DB::statement($statement);
    }

    public function down(): void
    {
        // Nothing to undo: the statement is the test's, and a tenant database
        // built for one test is dropped with the tenant.
    }
};
