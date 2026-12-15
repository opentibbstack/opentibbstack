<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use RuntimeException;
use Throwable;

/**
 * The landlord schema built once per process, and the test's rows undone by a
 * transaction (task P2-T0c).
 *
 * For a test that needs landlord rows and no schema change: it writes tenants,
 * identities, memberships or failed jobs, reads them back, and the transaction
 * is rolled back afterwards. One rollback replaces one drop-every-table and one
 * migration run, which is the whole of this task.
 *
 * Three things to know before moving a file onto it:
 *
 *  - **No DDL.** MySQL commits the open transaction implicitly before any
 *    `CREATE`, `ALTER`, `DROP`, `RENAME` or `TRUNCATE`. A test that provisions
 *    a real tenant runs DDL, so it cannot be isolated this way; it keeps
 *    {@see RefreshesLandlordDatabase} until task P2-T0d gives it a targeted
 *    cleanup. The teardown below detects the implicit commit and fails the
 *    test rather than letting it pass over committed rows.
 *  - **No purge and no reconnect.** `DB::purge()` throws the open transaction
 *    away with the PDO. Detected by the same check.
 *  - **Ids are not reused.** MySQL does not roll back `AUTO_INCREMENT`, so ids
 *    climb across a run. A test that asserts a literal id does not belong here.
 *
 * The audit log is append-only (AGENTS.md rule 20) and nothing here deletes
 * from it: rows a test writes inside the transaction disappear because the
 * transaction is rolled back, which is not an UPDATE, a DELETE or a TRUNCATE
 * and so is not a statement the policy has anything to say about.
 * `$landlordAuditBaseline` is still the highest id before the test, so every
 * assertion that counts entries after the baseline reads what it always read.
 */
trait RollsBackLandlordRows
{
    use RefreshesLandlordDatabase;

    /**
     * The object id of the PDO that holds this test's transaction.
     */
    private ?int $landlordTransactionPdo = null;

    protected function landlordSchemaNeedsFullRefresh(): bool
    {
        return false;
    }

    /**
     * Open the transaction the test runs inside.
     *
     * ensureLandlordSchema() is called here, before the transaction opens,
     * rather than relying on the order Laravel fires the traits' setUp methods
     * in: a rebuild is DDL, and DDL inside the transaction is the one thing
     * this trait cannot survive. Calling it twice costs nothing — the second
     * call returns on the verified flag without a query.
     */
    protected function setUpRollsBackLandlordRows(): void
    {
        $this->ensureLandlordSchema();

        $connection = DB::connection(LandlordMigrations::CONNECTION);

        $connection->beginTransaction();

        $this->landlordTransactionPdo = spl_object_id($connection->getPdo());

        $this->landlordAuditBaseline = (int) $connection->table(AuditEntry::TABLE)->max('id');
    }

    /**
     * Undo the test's rows, or fail the test because they cannot be undone.
     *
     * See {@see OpenLandlordTransaction} for what is checked and what was
     * measured on MySQL 8.4. When the transaction is gone, the rollback is
     * still attempted — it resets Laravel's own counter and does not throw —
     * the process is marked dirty, because a DDL statement may have left the
     * schema somewhere the row check cannot see, and then the test fails.
     */
    protected function tearDownRollsBackLandlordRows(): void
    {
        $connection = DB::connection(LandlordMigrations::CONNECTION);

        $stillOpen = OpenLandlordTransaction::isStillOpen($connection, $this->landlordTransactionPdo);
        $signals = $stillOpen ? '' : OpenLandlordTransaction::describe($connection, $this->landlordTransactionPdo);

        try {
            $connection->rollBack();
        } catch (Throwable $exception) {
            if ($stillOpen) {
                throw $exception;
            }
        }

        $this->landlordTransactionPdo = null;

        if ($stillOpen) {
            return;
        }

        LandlordSchemaState::markDirty();

        throw new RuntimeException(
            'This test lost the transaction that was supposed to undo its rows, so whatever it wrote is '
            .'committed in the shared test database: '.$signals.'. A DDL statement, a DB::purge() or a '
            .'reconnect does this. Put the file back on Tests\Support\RefreshesLandlordDatabase.',
        );
    }
}
