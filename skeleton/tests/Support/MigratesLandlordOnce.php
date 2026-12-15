<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The landlord schema, built once per process, with no cleanup at all (task
 * P2-T0c).
 *
 * For a test that reads the schema and writes nothing: column lists, index
 * lists, foreign keys, collations. Those tests pay about 0.57 seconds each for
 * a rebuild they cannot observe.
 *
 * It is the right trait only when the test writes no row. A test that writes
 * one and relies on it being gone afterwards wants
 * {@see RollsBackLandlordRows}; a test that damages the schema wants
 * {@see RefreshesLandlordDatabase}.
 */
trait MigratesLandlordOnce
{
    use RefreshesLandlordDatabase;

    protected function landlordSchemaNeedsFullRefresh(): bool
    {
        return false;
    }
}
