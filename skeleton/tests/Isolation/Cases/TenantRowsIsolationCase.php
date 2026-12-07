<?php

declare(strict_types=1);

namespace Tests\Isolation\Cases;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use Tests\Isolation\IsolationCase;
use Tests\Isolation\IsolationProbe;
use Tests\Isolation\IsolationSurface;

/**
 * Rows in a tenant's own database (Phase 1 acceptance check "A request on
 * tenant A's subdomain can never read tenant B's rows").
 *
 * The one surface that is wired today: the switch-tenant task points the tenant
 * connection at the current tenant's database, as that tenant's own MySQL user
 * (task T5b), and the creation command gives each tenant a database and an
 * account that reaches only it (task T6).
 *
 * The table is created by this case rather than by a migration. The tenant
 * migration folder is empty until task T3a and there are no tenant models until
 * Phase 2, so a harness that waited for one of those would prove nothing for a
 * whole task; and when the first real tenant table does arrive, this case does
 * not have to change or collide with it.
 *
 * Every statement here runs on {@see TenantConnection::NAME} with no database,
 * username, password or table prefix named anywhere (AGENTS.md rule 5). That is
 * what makes the read meaningful: if the connection has not followed the
 * tenant, the very same query returns the previous tenant's rows.
 */
final class TenantRowsIsolationCase implements IsolationCase
{
    public function surface(): IsolationSurface
    {
        return IsolationSurface::Database;
    }

    public function name(): string
    {
        return 'probe rows on the tenant connection';
    }

    public function prepare(Tenant $tenant): void
    {
        $schema = Schema::connection(TenantConnection::NAME);

        if ($schema->hasTable(IsolationProbe::TABLE)) {
            return;
        }

        $schema->create(IsolationProbe::TABLE, static function (Blueprint $table): void {
            $table->id();
            $table->string(IsolationProbe::COLUMN, 64);
        });
    }

    public function write(Tenant $tenant, string $marker): void
    {
        DB::connection(TenantConnection::NAME)
            ->table(IsolationProbe::TABLE)
            ->insert([IsolationProbe::COLUMN => $marker]);
    }

    public function readAll(Tenant $tenant): array
    {
        return DB::connection(TenantConnection::NAME)
            ->table(IsolationProbe::TABLE)
            ->orderBy(IsolationProbe::COLUMN)
            ->pluck(IsolationProbe::COLUMN)
            ->map(static fn (mixed $marker): string => (string) $marker)
            ->values()
            ->all();
    }

    /**
     * With no tenant current the tenant connection refuses to exist at all: the
     * template in `config/database.php` carries no database name and no
     * credentials, and the resolver throws TenantDatabaseUnusable rather than
     * falling back to the landlord connection (task T5b). The throw is the pass.
     */
    public function readWithoutTenant(): array
    {
        return $this->readAll(new Tenant);
    }
}
