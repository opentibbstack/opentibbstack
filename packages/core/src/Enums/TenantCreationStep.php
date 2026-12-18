<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Enums;

/**
 * The steps of creating a tenant, in the order they run (Phase 1 deliverable 4,
 * task T6).
 *
 * Creating a tenant is seven things that cannot share a transaction: one
 * landlord transaction, then three statements on a MySQL server that does not
 * roll back DDL, then a migration run, then the seeding of the tenant's
 * defaults in its own database, then a second landlord transaction. So a failure
 * has to say *where* it stopped, because what is left behind differs at every
 * step and an operator's next move differs with it.
 *
 * The step appears on `TenantCreationFailed` and in the `tenant.creation_failed`
 * audit entry's context, which is why it is a published enum rather than a
 * string: both are read later by somebody deciding what to clean up.
 *
 * Published surface (decision 0014 section 2).
 */
enum TenantCreationStep: string
{
    /**
     * The landlord transaction that inserts the tenant row as `suspended` and
     * writes `tenant.creation_started`.
     *
     * The only step that rolls back completely. A failure here — a subdomain
     * already taken, most often — leaves no row, so nothing is spent and the
     * same subdomain can be tried again once whatever holds it is gone.
     */
    case Row = 'row';

    /**
     * `CREATE DATABASE` for the tenant's own database.
     */
    case Database = 'database';

    /**
     * `CREATE USER` for the tenant's own MySQL account.
     */
    case Account = 'account';

    /**
     * `GRANT` of that account's privileges on that one database.
     */
    case Grants = 'grants';

    /**
     * The tenant migrations, run inside the new database as its own account.
     */
    case Migrations = 'migrations';

    /**
     * Seeding the tenant's defaults: the three built-in roles and their
     * permission grants, written inside the new database while the tenant is
     * still `suspended` (decision 0019, MASTERPLAN Phase 2 deliverable 15,
     * task T5).
     *
     * A failure here leaves the same thing a failed migration leaves: the
     * rollback drops the tables — which takes the seeded rows with them, so no
     * un-audited role row survives — and drops the account, the database is
     * left in place and empty, and the tenant stays `suspended`. No code path
     * deletes a tenant database (decision 0008).
     */
    case Seeding = 'seeding';

    /**
     * The landlord transaction that flips the tenant to `active` and writes
     * `tenant.created`.
     *
     * A failure here leaves a complete, working tenant that is still
     * `suspended`. Nothing is torn down: no code path deletes a tenant database
     * (decision 0008). A platform admin activates it with a state command.
     */
    case Activation = 'activation';

    /**
     * Whether a failure at this step has consumed the tenant row, and with it
     * the subdomain.
     *
     * Subdomains are never reissued: a failed tenant keeps its row and the
     * unique index on `tenants.subdomain` prevents reuse. Every step after the
     * insert has therefore spent the name, and the operator has to choose
     * another one rather than re-run the command.
     */
    public function spendsTheSubdomain(): bool
    {
        return $this !== self::Row;
    }
}
