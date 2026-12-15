<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Models\Landlord;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\Multitenancy\Models\Concerns\UsesLandlordConnection;

/**
 * One membership: this identity belongs to that tenant (decision 0004,
 * Phase 2 deliverable 1).
 *
 * Both sides of the row live in the landlord database, so the row carries real
 * foreign keys. It records that access exists and when it was granted, and
 * nothing more: what the identity may do inside the tenant is held in that
 * tenant's own database (decision 0018), and a role assignment there carries the
 * central identity id with no foreign key back across the database boundary.
 *
 * It lives on the landlord connection and nowhere else (AGENTS.md rules 5
 * and 6).
 *
 * ## A model, not a bare pivot
 *
 * This is an ordinary model with its own key rather than a `Pivot`, for two
 * reasons that both arrive later in Phase 2: a membership is the subject of an
 * audit entry, and `subject_id` is a record id; and per-tenant suspension
 * (task T15, deliverable 11) adds columns to this row. A composite-key pivot
 * would have to grow a key and a model at the moment either happened.
 *
 * Nothing reads a membership in task T1. The tenant picker (deliverable 4) and
 * the handoff token (deliverable 3) are the first readers, and per-tenant
 * suspension is the first thing to make a membership mean less than "may enter".
 * Until then a row here is a fact on record, not a decision anything acts on.
 *
 * Not final. Published models are the public API (decision 0014 section 1), and
 * an application may extend one. The table and the relation names `identity` and
 * `tenant` are therefore frozen surface.
 *
 * @property int $id
 * @property int $identity_id
 * @property int $tenant_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class IdentityTenant extends Model
{
    use UsesLandlordConnection;

    /**
     * The table name, as one constant rather than a literal repeated in the
     * migration, the identity model's relation and the tests.
     */
    public const string TABLE = 'identity_tenant';

    /**
     * Named rather than inferred: Eloquent would guess `identity_tenants` from
     * the class name, and the table is named for the pair it joins.
     *
     * @var string|null
     */
    protected $table = self::TABLE;

    /**
     * Nothing is mass assignable, for the reason `Identity` gives: a column
     * added by a later migration is closed by default (AGENTS.md rule 17). Task
     * T1 ships no write path, so there is nothing to open yet.
     *
     * Which identity and which tenant a membership is for is never taken from
     * input (AGENTS.md rule 17): the task that grants the first membership
     * resolves both on the server and audits what it wrote.
     *
     * @var array<string>
     */
    protected $guarded = ['*'];

    /**
     * @return BelongsTo<Identity, $this>
     */
    public function identity(): BelongsTo
    {
        return $this->belongsTo(Identity::class, 'identity_id');
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }
}
