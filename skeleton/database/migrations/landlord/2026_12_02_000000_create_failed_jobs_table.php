<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Landlord migration: the failed-queue-job table.
 *
 * Cache, session and queue data live in Redis (decision 0002), so the stock
 * Laravel cache, jobs and sessions tables are gone. Failed jobs are the one
 * piece of queue state that has to outlive Redis, because a job that failed is
 * evidence a human has to look at. It is central rather than per-tenant: a job
 * can fail before its tenant is resolved, and one list is what an operator
 * wants to read.
 *
 * Column classification (AGENTS.md rule 10). Every column here is `plain`:
 *
 *  - uuid, connection, queue: queue plumbing, no personal data;
 *  - payload: plain because rule 11 forbids personal or clinical data in a
 *    queue payload at all, so a payload holds identifiers and class names
 *    only. Phase 1 task T9 adds the test that proves tenant jobs carry an
 *    identifier rather than record data;
 *  - exception: plain for the same reason — rule 11 forbids personal data in
 *    exception messages;
 *  - failed_at: a timestamp.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('failed_jobs');
    }
};
