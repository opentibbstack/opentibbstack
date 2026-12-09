<?php

declare(strict_types=1);

use OpenTibbStack\Core\Console\MigrateTenantsCommand;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\TenantSelection;
use OpenTibbStack\Core\Tenancy\TenantWorkStates;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * Which tenants a run covers (Phase 1 task T3a, extracted in task T9).
 *
 * `ots:migrate-tenants` shipped this logic in task T3a and
 * tests/Feature/MigrateTenantsSelectionTest.php pins its behaviour through the
 * command. This file tests the extracted class directly, so a second caller —
 * every per-tenant scheduled command, through
 * OpenTibbStack\Core\Console\RunsForEachTenant — is not relying on a command's
 * tests for its selection.
 *
 * Tenant rows only: selection reads the `state`, `id` and `subdomain` columns
 * and nothing else, so nothing here is provisioned and no database is left on
 * the server.
 */

uses(RefreshesLandlordDatabase::class);

/**
 * A tenant row in one state, with no database behind it.
 */
function selectionTenant(string $subdomain, TenantState $state = TenantState::Active): Tenant
{
    $tenant = new Tenant;

    $tenant->forceFill([
        'name' => 'Practice '.$subdomain,
        'subdomain' => $subdomain,
        'database' => 'ots_t_sel_'.str_replace('-', '_', $subdomain),
        'db_username' => 'ots_t_sel_'.str_replace('-', '_', $subdomain),
        'db_password' => 'tenant-db-password-'.$subdomain,
        'state' => $state,
    ]);

    $tenant->save();

    return $tenant;
}

beforeEach(function (): void {
    $this->selection = app(TenantSelection::class);

    $this->active = selectionTenant('sel-active');
    $this->readOnly = selectionTenant('sel-read-only', TenantState::ReadOnly);
    $this->suspended = selectionTenant('sel-suspended', TenantState::Suspended);
    $this->exited = selectionTenant('sel-exited', TenantState::Exited);
});

it('derives its default states from the one source of truth', function (): void {
    // TenantWorkStates answers "may background work run for a tenant in this
    // state", and two callers need it: this selector, and the queue gate that
    // refuses a job at run time. A state that permitted a scheduled run but
    // refused a queued job would be a platform where the same work succeeds or
    // fails depending on how it was started, so neither holds its own list and
    // these three statements are pinned equal.
    expect(TenantSelection::defaultStates())->toBe(TenantWorkStates::permitted())
        ->and(MigrateTenantsCommand::defaultStates())->toBe(TenantWorkStates::permitted())
        ->and(TenantSelection::defaultStates())->toBe([TenantState::Active, TenantState::ReadOnly]);

    // And the other direction: every state the list holds permits work, and
    // every state it does not hold does not.
    foreach (TenantState::cases() as $state) {
        expect(in_array($state, TenantSelection::defaultStates(), true))
            ->toBe(TenantWorkStates::permitsBackgroundWork($state));
    }
});

it('selects active and read-only tenants by default', function (): void {
    $result = $this->selection->select(new Tenant, [], [], 'Nothing was done.');

    expect($result['refusal'])->toBeNull()
        ->and($result['ids'])->toBe([$this->active->id, $this->readOnly->id])
        ->and($result['info'])->toContain('active')
        ->and($result['info'])->toContain('read-only');
});

it('selects a state that is asked for, including suspended and exited', function (): void {
    $result = $this->selection->select(new Tenant, [], ['suspended', 'exited'], 'Nothing was done.');

    expect($result['refusal'])->toBeNull()
        ->and($result['ids'])->toBe([$this->suspended->id, $this->exited->id]);
});

it('refuses a state that is not one of the four, and selects nothing', function (): void {
    $result = $this->selection->select(new Tenant, [], ['paused'], 'Nothing was migrated.');

    expect($result['ids'])->toBe([])
        ->and($result['refusal'])->toContain('[paused]')
        ->and($result['refusal'])->toContain('decision 0008')
        ->and($result['refusal'])->toContain('Nothing was migrated.');
});

it('names a tenant by id and by subdomain', function (): void {
    $byId = $this->selection->select(new Tenant, [(string) $this->active->id], [], 'Nothing was done.');
    $bySubdomain = $this->selection->select(new Tenant, ['sel-active'], [], 'Nothing was done.');

    expect($byId['ids'])->toBe([$this->active->id])
        ->and($bySubdomain['ids'])->toBe([$this->active->id]);
});

it('selects a named tenant whatever its state', function (): void {
    $result = $this->selection->select(new Tenant, ['sel-suspended'], [], 'Nothing was done.');

    expect($result['refusal'])->toBeNull()
        ->and($result['ids'])->toBe([$this->suspended->id])
        ->and($result['info'])->toContain('whatever their state');
});

it('refuses the whole run when a named tenant matches nothing', function (): void {
    // An operator who named a tenant meant that tenant, and a typo in a
    // subdomain must not look like a successful run.
    $result = $this->selection->select(
        new Tenant,
        ['sel-active', 'sel-absent'],
        [],
        'Nothing was migrated.',
    );

    expect($result['ids'])->toBe([])
        ->and($result['refusal'])->toContain('[sel-absent]')
        ->and($result['refusal'])->toContain('decision 0015')
        ->and($result['refusal'])->toContain('Nothing was migrated.');
});

it('returns ids sorted and de-duplicated', function (): void {
    $result = $this->selection->select(
        new Tenant,
        ['sel-read-only', 'sel-active', (string) $this->active->id],
        [],
        'Nothing was done.',
    );

    expect($result['ids'])->toBe([$this->active->id, $this->readOnly->id]);
});

it('never matches a practice name', function (): void {
    // decision 0015: tenants.name is encrypted data, and a tenant is named by
    // its id or its subdomain and by nothing else.
    $result = $this->selection->select(new Tenant, ['Practice sel-active'], [], 'Nothing was done.');

    expect($result['ids'])->toBe([])
        ->and($result['refusal'])->not->toBeNull();
});

it('de-duplicates repeated states', function (): void {
    $result = $this->selection->select(new Tenant, [], ['active', 'active'], 'Nothing was done.');

    expect($result['ids'])->toBe([$this->active->id])
        ->and(substr_count((string) $result['info'], 'active'))->toBe(1);
});
