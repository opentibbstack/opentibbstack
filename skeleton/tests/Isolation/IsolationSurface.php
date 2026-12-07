<?php

declare(strict_types=1);

namespace Tests\Isolation;

/**
 * The tenant-scoped resources the isolation harness knows about (Phase 1
 * deliverable 9, task T7).
 *
 * A closed list. Every case here is either proved by an {@see IsolationCase} in
 * {@see IsolationRegistry::cases()} or declared unwired by a
 * {@see PendingSurface} in {@see IsolationRegistry::pending()}, and
 * `tests/Feature/Isolation/TenantIsolationCoverageTest.php` fails if a case is
 * in neither or in both. Adding a case here without doing one of the two fails
 * the suite, which is the point: a new kind of tenant-scoped resource cannot
 * arrive without an isolation test or an explicit, witnessed statement that it
 * is not wired yet (decision 0003, "Every new kind of tenant-scoped resource (a
 * cache store, a disk, a queue) needs a switching task and an isolation test").
 *
 * The first five come from MASTERPLAN Phase 1 deliverable 5 — "Per-tenant
 * switching tasks for: database connection, cache, sessions, queues, file
 * storage paths" — and from the acceptance check that names the same five as
 * things tenant A must never read of tenant B's: "rows, cache entries, session,
 * queued job data or files".
 *
 * The last two are here because a decision file's own text calls the resource
 * per-tenant. Nothing was added because it sounded tenant-shaped; each one
 * quotes the sentence that puts it on this list, in {@see IsolationRegistry}.
 */
enum IsolationSurface: string
{
    /**
     * Rows in a tenant's own database, reached through the tenant connection.
     */
    case Database = 'database';

    /**
     * Cache entries (AGENTS.md rule 8).
     */
    case Cache = 'cache';

    /**
     * Session data (AGENTS.md rule 8).
     */
    case Session = 'session';

    /**
     * Queued job payloads and the queue a job sits on (AGENTS.md rules 7
     * and 8).
     */
    case Queue = 'queue';

    /**
     * Stored files and the path they sit under (AGENTS.md rule 8).
     */
    case Files = 'files';

    /**
     * The in-memory partial-name search index (decision 0006).
     */
    case SearchIndex = 'search_index';

    /**
     * A tenant's own encryption key (decision 0005).
     */
    case EncryptionKey = 'encryption_key';

    /**
     * A human label for a failure message.
     */
    public function label(): string
    {
        return match ($this) {
            self::Database => 'the tenant database',
            self::Cache => 'the cache',
            self::Session => 'the session',
            self::Queue => 'the queue',
            self::Files => 'file storage',
            self::SearchIndex => 'the in-memory search index',
            self::EncryptionKey => 'the tenant encryption key',
        };
    }
}
