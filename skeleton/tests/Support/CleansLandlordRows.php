<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Identity\HandoffToken;
use OpenTibbStack\Core\Identity\KnownBrowser;
use OpenTibbStack\Core\Identity\PasskeyFactor;
use OpenTibbStack\Core\Identity\RecoveryCodeFactor;
use OpenTibbStack\Core\Identity\TotpFactor;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Landlord\Identity;
use OpenTibbStack\Core\Models\Landlord\IdentityTenant;
use Tests\TestCase;

/**
 * The landlord schema built once per process, and the test's rows deleted
 * around it (task P2-T0d).
 *
 * For a test that provisions a real tenant. Those tests run DDL — `CREATE
 * DATABASE`, `CREATE USER`, the tenant migrator, and the `ALTER TABLE tenants
 * AUTO_INCREMENT` the harness itself runs — so MySQL commits any open
 * transaction underneath them and {@see RollsBackLandlordRows} cannot isolate
 * them. They kept the full refresh until this task: 219 tests paying about 0.62
 * seconds each for a drop-every-table and a migration run, which was 136 of the
 * suite's 371 seconds.
 *
 * This trait replaces the refresh with four DELETEs. The schema comes from
 * {@see RefreshesLandlordDatabase::ensureLandlordSchema()}, which still rebuilds
 * once per process — a process that has not dropped the tables cannot know whose
 * rows it is reading — and after that every test starts from empty landlord
 * tables because this trait emptied them.
 *
 * ## What it deletes, and in what order
 *
 * `identity_handoff_token` first, because it is the only table with a
 * restricting foreign key to `identities` **and** to `tenants`. Then
 * `identity_tenant`, then the three factor tables — `identity_totp`,
 * `identity_passkey` and `identity_recovery_code` — because every one of those
 * foreign keys to `identities` is `restrictOnDelete`, so the parent cannot go
 * first. Then `identities`, `tenants` and `failed_jobs`. Query builder
 * throughout: no model, no event and no audit write on this path.
 *
 * ## What it never touches
 *
 *  - **`landlord_audit`.** The audit log is append-only (AGENTS.md rule 20) and
 *    no test harness is an exception to that. Entries therefore accumulate for
 *    the life of the process, which is why
 *    {@see RefreshesLandlordDatabase::$landlordAuditBaseline} is read here too:
 *    every assertion about what a test audited counts entries after its own
 *    baseline, never rows in the table.
 *  - **`migrations`.** Deleting a row there would make the once-per-process
 *    check rebuild, which is the cost this trait exists to avoid.
 *
 * ## Why it cleans in setUp as well as tearDown
 *
 * tearDown is the normal path. setUp is the net: a test killed mid-run, or a
 * test that threw before its own `afterEach` finished, leaves committed rows
 * behind, and the next test on this trait would otherwise count them. Deleting
 * in both places costs four statements against empty tables, which is a
 * millisecond.
 *
 * ## Why the order against the tenant-database teardown matters
 *
 * {@see CreatesTenantsForReal::cleanUpRealTenants()} works out which databases
 * and MySQL accounts to drop **from the `tenants` rows**. Deleting those rows
 * first would leave `ots_t_<id>_testing` databases on the server with nothing
 * naming them. It cannot happen: Laravel registers a trait's `tearDown<Trait>`
 * method as a `beforeApplicationDestroyed` callback
 * (Illuminate\Foundation\Testing\Concerns\InteractsWithTestCaseLifecycle::setUpTraits),
 * those callbacks run inside `parent::tearDown()`, and
 * {@see TestCase::tearDown()} runs `dropTestTenantDatabases()` and
 * `dropTestTenantAccounts()` before it calls `parent::tearDown()`. So this
 * cleanup is always last. Tests\Feature\LandlordRowCleanupTest proves the order
 * rather than trusting this paragraph.
 */
trait CleansLandlordRows
{
    use RefreshesLandlordDatabase;

    /**
     * The landlord tables this trait empties, children before parents.
     *
     * `landlord_audit` and `migrations` are deliberately absent; see the class
     * comment for both reasons.
     *
     * @var list<string>
     */
    private const array ROW_TABLES = [
        // Before `identities` **and** before `tenants`: this is the only table
        // in the suite with a restricting foreign key to both, so neither parent
        // can go first (task T10).
        HandoffToken::TABLE,
        IdentityTenant::TABLE,
        // The three factor tables, before `identities`: each one's foreign key to
        // it is `restrictOnDelete`, so the parent cannot go first. They were not
        // here until task T14, because every test that wrote a factor row was on
        // RollsBackLandlordRows; the recovery-code tests that need a second
        // connection cannot be (a second connection cannot see rows held in an
        // open transaction), so they are on this trait and these rows have to be
        // cleaned with the rest.
        TotpFactor::TABLE,
        PasskeyFactor::TABLE,
        RecoveryCodeFactor::TABLE,
        // Before `identities` for the same reason, from task T18: a completed
        // sign-in remembers the browser it happened on, and that row's foreign
        // key to `identities` is `restrictOnDelete` like every other child's.
        KnownBrowser::TABLE,
        Identity::TABLE,
        // A literal, because the released migration that creates this table
        // names it as one and the tenant model publishes no constant for it.
        // Adding one would change a published model's surface, which needs a
        // proposal (decision 0014).
        'tenants',
        'failed_jobs',
    ];

    protected function landlordSchemaNeedsFullRefresh(): bool
    {
        return false;
    }

    /**
     * Make sure the schema is there, then start the test from empty tables.
     *
     * ensureLandlordSchema() is called here rather than left to the order
     * Laravel fires the traits' setUp methods in, so the DELETEs below can never
     * run before the tables exist.
     */
    protected function setUpCleansLandlordRows(): void
    {
        $this->ensureLandlordSchema();

        $this->cleanLandlordRows();

        $this->landlordAuditBaseline = (int) DB::connection(LandlordMigrations::CONNECTION)
            ->table(AuditEntry::TABLE)
            ->max('id');
    }

    /**
     * Leave the landlord tables as this test found them.
     *
     * Runs after the tenant databases and MySQL accounts have been dropped; see
     * the class comment for why that order holds.
     */
    protected function tearDownCleansLandlordRows(): void
    {
        $this->cleanLandlordRows();
    }

    /**
     * Delete every row this suite writes to the landlord database.
     *
     * Not `truncate`: TRUNCATE is DDL, it is refused on a protected table
     * outright, and it would reset `AUTO_INCREMENT`, which the real-tenant
     * harness sets itself for every test. DELETE with no where clause on tables
     * holding a handful of rows is what this needs.
     *
     * The guard first, the same one
     * {@see RefreshesLandlordDatabase::ensureLandlordSchema()} runs: the setUp
     * path has already checked by the time this is reached through it, but the
     * tearDown path re-enters nothing and a direct call checks nothing at all,
     * and this method deletes rows. Stating the requirement here costs no query —
     * the connection knows its own database name — and means no entry point on
     * this trait deletes a row without it.
     */
    protected function cleanLandlordRows(): void
    {
        $this->guardLandlordTestDatabase();

        $connection = DB::connection(LandlordMigrations::CONNECTION);

        foreach (self::ROW_TABLES as $table) {
            $connection->table($table)->delete();
        }
    }
}
