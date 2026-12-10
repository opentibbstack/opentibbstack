<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\Migrations\Migrator;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Exceptions\TenantDatabaseUnusable;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantMigrations;
use OpenTibbStack\Core\Tenancy\TenantWriteGate;
use RuntimeException;

/**
 * A tenant migration step that records what it was asked to do and never
 * touches MySQL (Phase 1 task T11).
 *
 * `TenantMigrations` is internal and unsealed, and this replaces it whole
 * through the container — the same arrangement the task T6 creation-failure
 * tests and `tests/Feature/MigrateTenantsSelectionTest.php` use, and for the
 * same reason: there is no test-only branch in the code under test, and a real
 * tenant database costs a provisioned database and a MySQL account per case.
 *
 * It exists as a support class rather than inside one test file because two
 * files need it: the state command's own tests and the resume-ordering tests.
 *
 * ## What it is for in task T11
 *
 * {@see $stateAtRun} is the ordering proof. `ChangeTenantState` migrates a
 * tenant **before** it writes the tenant's new state, so every entry here has to
 * be the state the tenant was leaving. A run that wrote the state first would
 * record the new one, and the whole guarantee — that nothing is admitted for a
 * tenant whose schema is behind — would be gone without a test noticing.
 *
 * The state is read back off the landlord row rather than off the model handed
 * in, because the model is what the code under test holds and could be stale in
 * exactly the way this is checking for.
 */
final class SpyTenantMigrations extends TenantMigrations
{
    /**
     * The tenant ids `assertReachable()` was called for, in order.
     *
     * @var list<int>
     */
    public array $reached = [];

    /**
     * The tenant ids `runFor()` was called for, in order.
     *
     * @var list<int>
     */
    public array $ran = [];

    /**
     * The state the tenant's landlord row held when `runFor()` was entered, per
     * call, in order.
     *
     * @var list<TenantState|null>
     */
    public array $stateAtRun = [];

    /**
     * Tenant ids that cannot be reached. Reported as unreachable.
     *
     * @var list<int>
     */
    public array $unreachable = [];

    /**
     * Tenant ids whose migration throws.
     *
     * @var list<int>
     */
    public array $failing = [];

    /**
     * What `runFor()` reports as having run, for a tenant that is neither
     * unreachable nor failing.
     *
     * @var list<string>
     */
    public array $reports = ['2026_12_10_000002_create_t11_probe_table'];

    /**
     * Run inside `runFor()`, after the state has been recorded and before it
     * returns.
     *
     * For the one case that needs something to happen while a migration is in
     * flight: the migration lock expiring under a resume.
     *
     * @var Closure(Tenant): void|null
     */
    public ?Closure $duringRun = null;

    /**
     * Build the spy and bind it, so a test gets one in one line.
     */
    public static function install(): self
    {
        $spy = new self(app(Migrator::class), app(), app(TenantWriteGate::class));

        app()->instance(TenantMigrations::class, $spy);

        return $spy;
    }

    public function assertReachable(Tenant $tenant): void
    {
        $this->reached[] = $tenant->id;

        if (in_array($tenant->id, $this->unreachable, true)) {
            throw TenantDatabaseUnusable::missingValue('database', $tenant->id);
        }
    }

    public function runFor(Tenant $tenant, ?OutputStyle $output = null, array $options = []): array
    {
        $this->ran[] = $tenant->id;

        // Read off the landlord row, not off $tenant: the model is what the code
        // under test holds, and a stale model is what this is checking for.
        $this->stateAtRun[] = Tenant::query()->find($tenant->id)?->state;

        if ($this->duringRun instanceof Closure) {
            ($this->duringRun)($tenant);
        }

        if (in_array($tenant->id, $this->failing, true)) {
            throw new RuntimeException('a tenant migration failed');
        }

        return $this->reports;
    }
}
