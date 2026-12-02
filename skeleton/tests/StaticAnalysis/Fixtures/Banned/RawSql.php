<?php

declare(strict_types=1);

namespace Tests\StaticAnalysis\Fixtures\Banned;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Facades\DB;
use Tests\StaticAnalysis\Fixtures\Support\FixtureRecord;

/**
 * Fixture: raw SQL outside the framework database helpers (rule 21). The same
 * calls in tests/StaticAnalysis/Fixtures/Allowed/Core/Database must stay
 * unreported. Never executed.
 */
final class RawSql
{
    public function dbFacade(string $sql): void
    {
        DB::raw('count(*)'); // EXPECT: ots.rawSql.dbRaw
        DB::statement($sql); // EXPECT: ots.rawSql.dbStatement
        DB::unprepared($sql); // EXPECT: ots.rawSql.dbUnprepared
        DB::select($sql); // EXPECT: ots.rawSql.dbSelect
        DB::insert($sql); // EXPECT: ots.rawSql.dbInsert
        DB::update($sql); // EXPECT: ots.rawSql.dbUpdate
        DB::delete($sql); // EXPECT: ots.rawSql.dbDelete
    }

    public function queryBuilder(): void
    {
        DB::table('users')->whereRaw('1 = 1'); // EXPECT: ots.rawSql.whereRaw
        DB::table('users')->selectRaw('count(*) as total'); // EXPECT: ots.rawSql.selectRaw
        DB::table('users')->orderByRaw('name desc'); // EXPECT: ots.rawSql.orderByRaw
        DB::table('users')->groupBy('name')->havingRaw('count(*) > 1'); // EXPECT: ots.rawSql.havingRaw
    }

    /**
     * A model query forwards these to the underlying query builder, so they are
     * reported by the query-builder ban.
     */
    public function modelQuery(): void
    {
        FixtureRecord::query()->whereRaw('1 = 1'); // EXPECT: ots.rawSql.whereRaw
        FixtureRecord::query()->selectRaw('count(*) as total'); // EXPECT: ots.rawSql.selectRaw
        FixtureRecord::query()->orderByRaw('name desc'); // EXPECT: ots.rawSql.orderByRaw
        FixtureRecord::query()->groupBy('name')->havingRaw('count(*) > 1'); // EXPECT: ots.rawSql.havingRaw
    }

    /**
     * The Eloquent builder forwards these to the query builder too, so an
     * explicitly typed Eloquent builder is reported by the same ban. This is
     * why phpstan-disallowed.neon carries no separate Eloquent entries: they
     * would never fire.
     *
     * @param  EloquentBuilder<FixtureRecord>  $builder
     */
    public function eloquentBuilder(EloquentBuilder $builder): void
    {
        $builder->whereRaw('1 = 1'); // EXPECT: ots.rawSql.whereRaw
        $builder->selectRaw('count(*) as total'); // EXPECT: ots.rawSql.selectRaw
        $builder->orderByRaw('name desc'); // EXPECT: ots.rawSql.orderByRaw
        $builder->havingRaw('count(*) > 1'); // EXPECT: ots.rawSql.havingRaw
    }

    public function connection(string $sql): void
    {
        DB::connection()->statement($sql); // EXPECT: ots.rawSql.connectionStatement
        DB::connection()->unprepared($sql); // EXPECT: ots.rawSql.connectionUnprepared
    }
}
