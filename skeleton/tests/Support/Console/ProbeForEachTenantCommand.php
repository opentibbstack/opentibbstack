<?php

declare(strict_types=1);

namespace Tests\Support\Console;

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\RunsForEachTenantCommand;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantConnection;
use RuntimeException;

/**
 * A per-tenant command, built the way
 * `OpenTibbStack\Core\Console\RunsForEachTenantCommand` says to build one
 * (Phase 1 task T9).
 *
 * A fixture rather than a shipped command: Phase 1 has no per-tenant scheduled
 * work, and inventing some would be building ahead (`AGENTS.md` rule 1). It
 * exists so the trait is proved against a real command — the three options in a
 * real signature, Artisan's real exit code, the real table — rather than by
 * calling the trait's method directly.
 *
 * `--fail-for` makes one named tenant's work throw, which is how the "one
 * tenant's failure does not stop the others, and is reported" behaviour is
 * tested through a command.
 *
 * `--write` makes the work insert a row into a table in the tenant's own
 * database (task T10), which is how "a write from inside a per-tenant command is
 * refused for a read-only tenant" is tested through a command rather than
 * through a statement. The table has to exist in that tenant's database, so only
 * a test that provisioned its tenants for real passes it.
 */
final class ProbeForEachTenantCommand extends RunsForEachTenantCommand
{
    /**
     * Which tenants the work ran for, in order, as ids.
     *
     * @var list<int>
     */
    public static array $ran = [];

    protected $signature = 'ots:test-each-tenant
        {--tenant=* : One tenant, by id or subdomain. Repeatable. Selects that tenant whatever its state}
        {--state=* : Run on these states instead of the default}
        {--stop-on-failure : Stop at the first tenant that fails instead of continuing}
        {--fail-for= : Throw for the tenant with this subdomain}
        {--write= : Insert a row into this table in each tenant database, as table:column:marker}';

    protected $description = 'Test fixture: run a probe for each tenant';

    public static function forget(): void
    {
        self::$ran = [];
    }

    public function handle(): int
    {
        $failFor = $this->option('fail-for');
        $write = $this->option('write');

        return $this->runForEachTenant(function (Tenant $tenant) use ($failFor, $write): void {
            self::$ran[] = (int) $tenant->getKey();

            if (is_string($failFor) && $failFor !== '' && $tenant->subdomain === $failFor) {
                throw new RuntimeException('the probe was told to fail for this tenant');
            }

            if (is_string($write) && $write !== '') {
                $this->writeRow($write);
            }
        });
    }

    /**
     * Insert one row into the current tenant's database.
     *
     * The connection is named because this is a probe for that connection, and
     * because the table exists in no other database. A feature command would
     * reach the same gate through an Eloquent model.
     */
    private function writeRow(string $specification): void
    {
        [$table, $column, $marker] = array_pad(explode(':', $specification, 3), 3, '');

        DB::connection(TenantConnection::NAME)->table($table)->insert([$column => $marker]);
    }
}
