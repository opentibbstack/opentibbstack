<?php

declare(strict_types=1);

namespace Tests\StaticAnalysis\Fixtures\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * An Eloquent model for the static-analysis fixtures to query.
 *
 * The raw-SQL fixtures need a model so they can prove that Eloquent forwards
 * whereRaw(), selectRaw(), orderByRaw() and havingRaw() to the query builder
 * and is therefore caught by the query-builder bans. They used to use the stock
 * App\Models\User, which Phase 1 removed: models belong in the core package
 * under Models\Landlord or Models\Tenant (decision 0014), and the central
 * identity schema is written in Phase 2.
 *
 * This model is not a stand-in for that one. It has no table, no migration and
 * no behaviour, it sits outside every architecture layer, and it is never
 * executed or instantiated — PHPStan only reads it.
 */
final class FixtureRecord extends Model
{
    //
}
