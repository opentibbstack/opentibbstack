<?php

declare(strict_types=1);

namespace Tests\Isolation;

use OpenTibbStack\Core\Models\Landlord\Tenant;

/**
 * One tenant-scoped resource, and how to write a marker into it and read it
 * back (Phase 1 deliverable 9, task T7).
 *
 * This is how a later task says "this feature touches tenant data, here is its
 * isolation case" (AGENTS.md rule 9): implement this interface, register the
 * class in {@see IsolationRegistry::cases()}, and the matrix in
 * `tests/Feature/Isolation/TenantIsolationMatrixTest.php` runs it against every
 * tenant it built.
 *
 * ## The case supplies access, never the assertion
 *
 * A case is deliberately given no say in what isolation means. It writes a
 * marker it is handed and reads back what the current tenant can see;
 * {@see IsolationMatrix} decides whether that is isolation, and it asks the same
 * three questions of every surface:
 *
 *  1. each tenant sees its own marker;
 *  2. each tenant sees no other tenant's marker;
 *  3. with no tenant current, the read is either refused or sees no marker at
 *     all.
 *
 * So a weak case can fail the matrix but cannot weaken it (AGENTS.md rule 27).
 *
 * ## Markers
 *
 * A marker is an opaque string the harness generates, never personal or
 * clinical data (AGENTS.md rule 11). A case stores it as it is and returns it
 * unchanged, so a marker read on the wrong side is recognisable in a failure
 * message.
 */
interface IsolationCase
{
    /**
     * Which resource this case covers. One case per surface today; the registry
     * allows several, and the matrix runs all of them.
     */
    public function surface(): IsolationSurface;

    /**
     * A short name for failure messages, for example "probe rows on the tenant
     * connection".
     */
    public function name(): string;

    /**
     * Make the resource ready for one tenant, with that tenant current.
     *
     * The tenant's database, account and schema already exist; this is for
     * whatever the case itself needs on top, such as a table that no migration
     * ships yet. Called once per tenant, before any write.
     */
    public function prepare(Tenant $tenant): void;

    /**
     * Write one marker for the current tenant.
     *
     * Called with $tenant current. A case must reach the resource the way
     * production code reaches it, and must never name a tenant's database,
     * connection, store, prefix or path by hand (AGENTS.md rule 5): a case that
     * did would prove its own arithmetic rather than the framework's switching.
     */
    public function write(Tenant $tenant, string $marker): void;

    /**
     * Every marker the current tenant can see.
     *
     * Called with $tenant current. The same read for every tenant, with nothing
     * tenant-specific in it, so a resource that has not followed the tenant
     * returns the previous tenant's markers and the matrix says so.
     *
     * @return list<string>
     */
    public function readAll(Tenant $tenant): array;

    /**
     * Every marker visible with no tenant current.
     *
     * Called after the last tenant has been forgotten. Throwing is a pass: a
     * resource that refuses to answer without a tenant is fail-closed, which is
     * what OTS wants. Returning markers is a failure. Returning an empty list
     * is a pass.
     *
     * @return list<string>
     */
    public function readWithoutTenant(): array;
}
