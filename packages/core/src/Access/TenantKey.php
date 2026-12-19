<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Access;

use Illuminate\Database\Eloquent\Model;
use Spatie\Multitenancy\Contracts\IsTenant;

/**
 * The current tenant's key, or nothing (Phase 2 task T7).
 *
 * One line of narrowing, in one place, because the access path reads the current
 * tenant from three callers — the permission middleware, the gate hook and the
 * resolver's memo key — and all three need the same answer to the same question.
 *
 * ## Why it is not just `->getKey()`
 *
 * Spatie's `IsTenant` contract declares `current()`, `makeCurrent()` and
 * `getDatabaseName()`, and **not** `getKey()`: a tenant is a model in every
 * implementation OTS ships, but the contract does not say so. Reaching for
 * `getKey()` on the contract is therefore a call the static analysis refuses,
 * correctly. The alternative — naming `Models\Landlord\Tenant` here — would put a
 * landlord model in the same class as the tenant models the resolver reads, which
 * `ots.landlordTenantMix` refuses (decision 0014 section 5).
 *
 * So the narrowing is to Eloquent's `Model`, which is neither: a tenant that is a
 * model has a key, and a tenant that is not has none, and a caller that gets
 * `null` refuses the request. Fail closed, with no cast and no assumption.
 *
 * Internal (decision 0014 section 3).
 */
final class TenantKey
{
    private function __construct() {}

    /**
     * The key of this tenant, if it has one that can address a row.
     *
     * A composite or object key is not one: the access path keys a membership
     * lookup and a memo entry by it, and both need a scalar.
     */
    public static function of(?IsTenant $tenant): int|string|null
    {
        if (! $tenant instanceof Model) {
            return null;
        }

        $key = $tenant->getKey();

        return is_int($key) || is_string($key) ? $key : null;
    }
}
