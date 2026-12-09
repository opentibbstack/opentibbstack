<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use OpenTibbStack\Core\Console\LandlordMigrations;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantIteration;
use OpenTibbStack\Core\Tenancy\TenantIterationResult;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * Running work for each of several tenants (Phase 1 deliverable 6, task T9).
 *
 * The helper MASTERPLAN deliverable 6 calls "a helper to run code for each
 * tenant", and the thing decision 0003 means by "Reports across tenants are not
 * possible with one query. They need the tenant-iteration helper".
 *
 * What has to hold, and what each test here is for: each tenant is made current
 * in turn; the tenant is forgotten after the work even when the work throws; one
 * tenant's failure does not stop the others and is reported; and no landlord
 * cursor is held open while the work runs.
 *
 * Tenant rows only — the work in these tests does not touch a tenant database,
 * so nothing is provisioned and no database is left behind.
 */

uses(RefreshesLandlordDatabase::class);

function iterationTenant(string $subdomain, TenantState $state = TenantState::Active): Tenant
{
    $tenant = new Tenant;

    $tenant->forceFill([
        'name' => 'Practice '.$subdomain,
        'subdomain' => $subdomain,
        'database' => 'ots_t_iter_'.str_replace('-', '_', $subdomain),
        'db_username' => 'ots_t_iter_'.str_replace('-', '_', $subdomain),
        'db_password' => 'tenant-db-password-'.$subdomain,
        'state' => $state,
    ]);

    $tenant->save();

    return $tenant;
}

beforeEach(function (): void {
    $this->iteration = app(TenantIteration::class);

    $this->one = iterationTenant('iter-one');
    $this->two = iterationTenant('iter-two');
    $this->three = iterationTenant('iter-three');

    $this->ids = [$this->one->id, $this->two->id, $this->three->id];
});

afterEach(function (): void {
    Tenant::forgetCurrent();
});

it('makes each selected tenant current in turn and forgets it after', function (): void {
    $seen = [];

    $results = $this->iteration->each(new Tenant, $this->ids, function (Tenant $tenant) use (&$seen): void {
        // The work sees the tenant it was called for as the current one, not
        // merely as an argument.
        $seen[] = [(int) $tenant->getKey(), Tenant::current()?->getKey()];
    });

    expect($seen)->toBe([
        [$this->one->id, $this->one->id],
        [$this->two->id, $this->two->id],
        [$this->three->id, $this->three->id],
    ]);

    expect($results)->toHaveCount(3)
        ->and(array_map(static fn (TenantIterationResult $r): string => $r->outcome, $results))
        ->toBe(array_fill(0, 3, TenantIterationResult::OUTCOME_DONE));

    expect(Tenant::checkCurrent())->toBeFalse();
});

it('forgets the tenant when the work throws', function (): void {
    $this->iteration->each(new Tenant, [$this->one->id], function (): void {
        throw new RuntimeException('the work failed');
    });

    expect(Tenant::checkCurrent())->toBeFalse();
});

it('continues after one tenant fails and reports every failure', function (): void {
    $ran = [];

    $results = $this->iteration->each(new Tenant, $this->ids, function (Tenant $tenant) use (&$ran): void {
        $ran[] = (int) $tenant->getKey();

        if ((int) $tenant->getKey() === $this->one->id) {
            throw new RuntimeException('the first one failed');
        }

        if ((int) $tenant->getKey() === $this->two->id) {
            throw new LogicException('and so did the second');
        }
    });

    // Every tenant had its turn, including the ones after the failures.
    expect($ran)->toBe($this->ids);

    expect(array_map(static fn (TenantIterationResult $r): string => $r->outcome, $results))->toBe([
        TenantIterationResult::OUTCOME_FAILED,
        TenantIterationResult::OUTCOME_FAILED,
        TenantIterationResult::OUTCOME_DONE,
    ]);

    // The failure is named by the exception's class, never by its message: a
    // QueryException's message carries the statement and its bindings
    // (AGENTS.md rules 11 and 12).
    expect($results[0]->failure)->toBe(RuntimeException::class)
        ->and($results[1]->failure)->toBe(LogicException::class)
        ->and($results[2]->failure)->toBeNull();
});

it('stops at the first failure when asked to', function (): void {
    $ran = [];

    $results = $this->iteration->each(new Tenant, $this->ids, function (Tenant $tenant) use (&$ran): void {
        $ran[] = (int) $tenant->getKey();

        throw new RuntimeException('the first one failed');
    }, stopOnFailure: true);

    expect($ran)->toBe([$this->one->id])
        ->and($results)->toHaveCount(1)
        ->and($results[0]->failed())->toBeTrue();
});

it('reports a tenant whose row went between selection and work', function (): void {
    // Not a failure of anything the run did, and not a state to invent.
    $gone = $this->two->id;

    DB::connection(LandlordMigrations::CONNECTION)->table('tenants')->where('id', $gone)->delete();

    $ran = [];

    $results = $this->iteration->each(new Tenant, $this->ids, function (Tenant $tenant) use (&$ran): void {
        $ran[] = (int) $tenant->getKey();
    });

    expect($ran)->toBe([$this->one->id, $this->three->id])
        ->and($results[1]->outcome)->toBe(TenantIterationResult::OUTCOME_GONE)
        ->and($results[1]->id)->toBe($gone)
        ->and($results[1]->failed())->toBeFalse();
});

it('holds no landlord cursor open while the work runs', function (): void {
    // Ids in, one find() per tenant inside the loop. If a cursor were held open
    // across the work, this landlord query from inside the callback would be
    // competing with it on the same connection. Spatie's own command trait
    // selects with ->cursor(), which is one of the three reasons it is not used.
    $counts = [];

    $this->iteration->each(new Tenant, $this->ids, function () use (&$counts): void {
        $counts[] = DB::connection(LandlordMigrations::CONNECTION)->table('tenants')->count();
    });

    expect($counts)->toBe([3, 3, 3]);
});

it('leaves no tenant current after the whole run, even when every tenant failed', function (): void {
    $this->iteration->each(new Tenant, $this->ids, function (): void {
        throw new RuntimeException('every one failed');
    });

    expect(Tenant::checkCurrent())->toBeFalse();
});

it('restores the tenant that was current before the run', function (): void {
    // execute() is spatie's and restores rather than forgets when something was
    // current; the outer finally then forgets. Asserted so a change to either
    // half is noticed: after the run nothing is current, whatever was before.
    $this->one->makeCurrent();

    $this->iteration->each(new Tenant, [$this->two->id], function (): void {});

    expect(Tenant::checkCurrent())->toBeFalse();
});

it('runs over a loaded collection without a second query per tenant', function (): void {
    $seen = [];

    $tenants = Tenant::query()->whereIn('id', $this->ids)->orderBy('id')->get();

    $results = $this->iteration->eachOf($tenants, function (Tenant $tenant) use (&$seen): void {
        $seen[] = Tenant::current()?->getKey();
    });

    expect($seen)->toBe($this->ids)
        ->and($results)->toHaveCount(3)
        ->and(Tenant::checkCurrent())->toBeFalse();
});

it('records a failure for one tenant in a loaded collection and carries on', function (): void {
    $tenants = Tenant::query()->whereIn('id', $this->ids)->orderBy('id')->get();

    $results = $this->iteration->eachOf($tenants, function (Tenant $tenant): void {
        if ((int) $tenant->getKey() === $this->one->id) {
            throw new RuntimeException('the first one failed');
        }
    });

    expect(array_map(static fn (TenantIterationResult $r): string => $r->outcome, $results))->toBe([
        TenantIterationResult::OUTCOME_FAILED,
        TenantIterationResult::OUTCOME_DONE,
        TenantIterationResult::OUTCOME_DONE,
    ]);
});
