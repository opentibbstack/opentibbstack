<?php

declare(strict_types=1);

namespace Tests\StaticAnalysis\Fixtures\Allowed\Core\Database;

use Illuminate\Support\Facades\DB;
use PDO;
use Tests\StaticAnalysis\Fixtures\Support\FixtureRecord;

/**
 * Fixture: the raw-SQL calls banned in Fixtures/Banned/RawSql.php and the raw
 * PDO access banned in Fixtures/Banned/RawPdoAccess.php, in a path that
 * phpstan-disallowed.neon allows. It proves the allowance for
 * OpenTibbStack\Core\Database works, and exists for no other reason: the
 * statement policy lives there now and the developer layer's database helpers
 * join it in Phase 5, and that namespace is the first glob on every one of
 * those bans. Never executed.
 */
final class DbHelperFixture
{
    public function rawPdoIsAllowedHere(PDO $pdo, string $sql): void
    {
        $pdo->exec($sql);
        $pdo->query($sql);
        $pdo->prepare($sql);
        DB::connection()->getPdo();
        DB::connection()->getReadPdo();
    }

    public function rawSqlIsAllowedHere(string $sql): void
    {
        DB::raw('count(*)');
        DB::statement($sql);
        DB::unprepared($sql);
        DB::select($sql);
        DB::insert($sql);
        DB::update($sql);
        DB::delete($sql);
        DB::connection()->statement($sql);
        DB::connection()->unprepared($sql);
        DB::connection()->select($sql);
        DB::connection()->selectOne($sql);
        DB::connection()->scalar($sql);
        DB::connection()->selectResultSets($sql);
        DB::connection()->selectFromWriteConnection($sql);
        DB::connection()->cursor($sql);
        DB::connection()->insert($sql);
        DB::connection()->update($sql);
        DB::connection()->delete($sql);
        DB::connection()->affectingStatement($sql);
        DB::connection()->raw('count(*)');
        DB::table('users')->whereRaw('1 = 1');
        DB::table('users')->selectRaw('count(*) as total');
        DB::table('users')->orderByRaw('name desc');
        DB::table('users')->groupBy('name')->havingRaw('count(*) > 1');
        DB::table('users')->orWhereRaw('1 = 1');
        DB::table('users')->fromRaw('(select 1) as one');
        DB::table('users')->groupByRaw('name');
        DB::table('users')->raw('count(*)');
        DB::table('users')->whereIntegerInRaw('id', [1, 2]);
        DB::table('users')->whereIntegerNotInRaw('id', [1, 2]);
        FixtureRecord::query()->whereRaw('1 = 1');
        FixtureRecord::query()->selectRaw('count(*) as total');
        FixtureRecord::query()->orderByRaw('name desc');
        FixtureRecord::query()->groupBy('name')->havingRaw('count(*) > 1');
    }
}
