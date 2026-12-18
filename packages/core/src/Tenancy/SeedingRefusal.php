<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

/**
 * Why a tenant's defaults were not seeded (MASTERPLAN Phase 2 deliverable 15,
 * task T5).
 *
 * One vocabulary for the writer ({@see SeedTenantDefaults}) and the sentence an
 * operator reads ({@see TenantSeedingRefused}), the shape
 * `OpenTibbStack\Core\Identity\MembershipRefusal` sets.
 *
 * Every case means **the seeding transaction rolled back**, so no role row and
 * no grant row from this run survives — and because a refusal fails
 * `CreateTenant` step 7, the rollback then drops the tables and the account too,
 * and the tenant stays `suspended`.
 *
 * No case carries a role name. `roles.name` is plain and a custom name is free
 * text a practice typed, so it never reaches a message, a log line, an audit
 * entry or a context bag — a role is named by `id` (Max, task T4).
 *
 * Internal, and deliberately not in `Core\Enums` (decision 0014 sections 2 and
 * 3): only the writer and its refusal name it, both `CoreInternal`, and nothing
 * outside core can reach the writer at all. Unlike `MembershipRefusal`, these
 * values are not stored in an audit context: a refused seeding is audited by
 * `CreateTenant` as `tenant.creation_failed` with the step, so renaming a case
 * here changes no recorded history.
 */
enum SeedingRefusal: string
{
    /**
     * A role already carries a built-in name but is not a built-in role.
     *
     * `built_in = 0` under one of the three names means a custom role a practice
     * made, or a hand-edited row. Seeding may neither grant onto it — the grants
     * would land on a role nobody reviewed — nor count it as its own, which
     * would make `built_in` a claim the data does not support. It is refused,
     * and an operator decides.
     *
     * Unreachable from `CreateTenant`, whose database is new and empty. It is
     * reachable from any later re-seeding path, and the check is written now so
     * that path cannot be built without it.
     */
    case BuiltInNameTaken = 'built_in_name_taken';

    /**
     * The seeding transaction failed for some other reason.
     *
     * Carries a `DriverDiagnosis`: a SQLSTATE and a driver error number, never
     * the driver's own message — which, for a duplicate key on `roles.name`, is
     * built out of the colliding role name.
     */
    case WriteFailed = 'write_failed';
}
