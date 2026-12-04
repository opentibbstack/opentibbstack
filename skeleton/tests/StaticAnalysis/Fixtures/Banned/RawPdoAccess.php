<?php

declare(strict_types=1);

namespace Tests\StaticAnalysis\Fixtures\Banned;

use Illuminate\Support\Facades\DB;
use PDO;

/**
 * Fixture: reaching the raw PDO handle, which runs statements with no bound
 * parameters and, more to the point, without passing the statement policy that
 * keeps the audit log append-only (AGENTS.md rule 20). The same calls in
 * tests/StaticAnalysis/Fixtures/Allowed/Core/Database must stay unreported.
 * Never executed.
 */
final class RawPdoAccess
{
    public function rawPdo(PDO $pdo, string $sql): void
    {
        $pdo->exec($sql); // EXPECT: ots.rawPdo.exec
        $pdo->query($sql); // EXPECT: ots.rawPdo.query
        $pdo->prepare($sql); // EXPECT: ots.rawPdo.prepare
    }

    public function connectionHandles(): void
    {
        DB::connection()->getPdo(); // EXPECT: ots.rawPdo.getPdo
        DB::connection()->getReadPdo(); // EXPECT: ots.rawPdo.getReadPdo
    }
}
