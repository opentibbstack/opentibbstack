<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Models\Landlord;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use OpenTibbStack\Core\Casts\TenantDatabasePassword;
use OpenTibbStack\Core\Enums\TenantState;
use Spatie\Multitenancy\Contracts\IsTenant;
use Spatie\Multitenancy\Models\Concerns\ImplementsTenant;
use Spatie\Multitenancy\Models\Concerns\UsesLandlordConnection;

/**
 * A tenant: one medical practice, with its own database and its own subdomain
 * (decision 0003, Phase 1 deliverable 1).
 *
 * This is the model that `multitenancy.tenant_model` points at, so it is what
 * spatie/laravel-multitenancy resolves for `IsTenant`, what the tenant finder
 * returns, and what a tenant-aware job carries. It replaces the package's own
 * `Spatie\Multitenancy\Models\Tenant`, which has no casts and therefore would
 * hand the switch-tenant task an encrypted string as a password.
 *
 * It lives on the landlord connection and nowhere else. `UsesLandlordConnection`
 * takes the connection name from the multitenancy configuration, so this model
 * never follows the default connection and never follows whichever tenant
 * happens to be current (AGENTS.md rules 5 and 6).
 *
 * Not final. Published models are the public API (decision 0014 section 1), and
 * an application is allowed to extend one; `TenancyServiceProvider` accepts a
 * subclass for that reason. The trade is that the public surface named here —
 * the table, the casts, the accessor names — is frozen and changing it needs a
 * proposal.
 *
 * Mass assignment is deliberately almost closed. Only `name` and `subdomain`
 * are fillable: the database name, the MySQL user, its password and the
 * lifecycle state are infrastructure and lifecycle, never anything a request
 * body gets a say in (AGENTS.md rule 17). The creation command (task T6) and
 * the state commands (task T11) set them explicitly, which also means a
 * `Tenant::create()` that forgets `state` fails on the NOT NULL column instead
 * of quietly creating an active tenant.
 *
 * @property int $id
 * @property string $name
 * @property string $subdomain
 * @property string $database
 * @property string $db_username
 * @property string|null $db_password decrypted on read; see TenantDatabasePassword
 * @property TenantState $state
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Tenant extends Model implements IsTenant
{
    use ImplementsTenant;
    use UsesLandlordConnection;

    /**
     * Named rather than inferred. The class is `Tenant` and the table is
     * `tenants`, so Eloquent would guess right today, but a subclass in an
     * application would not: `App\Landlord\PracticeTenant` would guess
     * `practice_tenants` and find nothing.
     *
     * @var string|null
     */
    protected $table = 'tenants';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'subdomain',
    ];

    /**
     * Keep the tenant's database password out of every array and JSON
     * representation of the model.
     *
     * This is not the protection — the cast is. It stops the decrypted value
     * reaching anything that serialises a model on its way to output, a log
     * line or an exception context (AGENTS.md rule 11), which is otherwise one
     * `toArray()` away.
     *
     * @var list<string>
     */
    protected $hidden = [
        'db_password',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => TenantState::class,
            'db_password' => TenantDatabasePassword::class,
        ];
    }
}
