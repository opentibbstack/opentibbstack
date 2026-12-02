<?php

declare(strict_types=1);

namespace Tests\StaticAnalysis\Fixtures\Allowed\Core\Database;

use Illuminate\Support\Facades\DB;
use Tests\StaticAnalysis\Fixtures\Support\FixtureRecord;

/**
 * Fixture: the raw-SQL calls banned in Fixtures/Banned/RawSql.php, in a path
 * that phpstan-disallowed.neon allows. It proves the allowance for
 * OpenTibbStack\Core\Database works, and exists for no other reason: the real
 * database helpers arrive in Phase 5 at packages/core/src/Database, which is
 * the first glob on every one of those bans. Never executed.
 */
final class DbHelperFixture
{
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
        DB::table('users')->whereRaw('1 = 1');
        DB::table('users')->selectRaw('count(*) as total');
        DB::table('users')->orderByRaw('name desc');
        DB::table('users')->groupBy('name')->havingRaw('count(*) > 1');
        FixtureRecord::query()->whereRaw('1 = 1');
        FixtureRecord::query()->selectRaw('count(*) as total');
        FixtureRecord::query()->orderByRaw('name desc');
        FixtureRecord::query()->groupBy('name')->havingRaw('count(*) > 1');
    }
}
