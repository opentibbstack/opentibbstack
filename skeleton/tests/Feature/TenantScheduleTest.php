<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use Tests\Support\Console\ProbeForEachTenantCommand;
use Tests\Support\RefreshesLandlordDatabase;

/*
 * Scheduled work that runs once per tenant (Phase 1 deliverable 6, task T9).
 *
 * MASTERPLAN deliverable 6 asks for "tenant-aware queued jobs and scheduled
 * commands, plus a helper to run code for each tenant", and its acceptance check
 * says "In `suspended`, login, API and scheduled jobs are all refused". This
 * file is the scheduled-command half, through a real Artisan command built on
 * OpenTibbStack\Core\Console\RunsForEachTenant.
 *
 * Phase 1 ships no per-tenant scheduled work of its own, so the command under
 * test is a fixture (Tests\Support\Console\ProbeForEachTenantCommand).
 * routes/console.php carries the documented example of registering one on the
 * scheduler, and schedules nothing.
 */

uses(RefreshesLandlordDatabase::class);

function scheduleTenant(string $subdomain, TenantState $state = TenantState::Active): Tenant
{
    $tenant = new Tenant;

    $tenant->forceFill([
        'name' => 'Practice '.$subdomain,
        'subdomain' => $subdomain,
        'database' => 'ots_t_sched_'.str_replace('-', '_', $subdomain),
        'db_username' => 'ots_t_sched_'.str_replace('-', '_', $subdomain),
        'db_password' => 'tenant-db-password-'.$subdomain,
        'state' => $state,
    ]);

    $tenant->save();

    return $tenant;
}

beforeEach(function (): void {
    ProbeForEachTenantCommand::forget();

    Artisan::registerCommand(new ProbeForEachTenantCommand);

    $this->active = scheduleTenant('sched-active');
    $this->readOnly = scheduleTenant('sched-read-only', TenantState::ReadOnly);
    $this->suspended = scheduleTenant('sched-suspended', TenantState::Suspended);
    $this->exited = scheduleTenant('sched-exited', TenantState::Exited);
});

afterEach(function (): void {
    Tenant::forgetCurrent();
});

it('runs a scheduled per-tenant command for active and read-only tenants only', function (): void {
    $exit = Artisan::call('ots:test-each-tenant');

    expect($exit)->toBe(0)
        ->and(ProbeForEachTenantCommand::$ran)->toBe([$this->active->id, $this->readOnly->id]);

    // The acceptance check: a suspended tenant gets no scheduled work, and
    // neither does an exited one.
    expect(ProbeForEachTenantCommand::$ran)->not->toContain($this->suspended->id)
        ->and(ProbeForEachTenantCommand::$ran)->not->toContain($this->exited->id);
});

it('runs for a suspended tenant only when it is named', function (): void {
    // Naming one tenant is explicit intent, the same rule ots:migrate-tenants
    // follows. The state default is what protects a suspended practice from a
    // scheduler, not a refusal to ever touch it.
    $exit = Artisan::call('ots:test-each-tenant', ['--tenant' => ['sched-suspended']]);

    expect($exit)->toBe(0)
        ->and(ProbeForEachTenantCommand::$ran)->toBe([$this->suspended->id]);
});

it('exits non-zero when one tenant failed and still runs the rest', function (): void {
    $exit = Artisan::call('ots:test-each-tenant', ['--fail-for' => 'sched-active']);

    expect($exit)->toBe(1)
        // The tenant after the failure still had its turn.
        ->and(ProbeForEachTenantCommand::$ran)->toBe([$this->active->id, $this->readOnly->id]);

    // Captured once: Artisan::output() drains the buffer, so a second call
    // returns an empty string.
    $output = Artisan::output();

    expect($output)->toContain('failed')
        ->and($output)->toContain('At least one tenant failed');
});

it('stops at the first failure when asked to', function (): void {
    $exit = Artisan::call('ots:test-each-tenant', [
        '--fail-for' => 'sched-active',
        '--stop-on-failure' => true,
    ]);

    expect($exit)->toBe(1)
        ->and(ProbeForEachTenantCommand::$ran)->toBe([$this->active->id]);
});

it('refuses a state that is not one of the four and runs nothing', function (): void {
    $exit = Artisan::call('ots:test-each-tenant', ['--state' => ['paused']]);

    expect($exit)->toBe(1)
        ->and(ProbeForEachTenantCommand::$ran)->toBe([])
        ->and(Artisan::output())->toContain('[paused]');
});

it('refuses a named tenant that matches nothing and runs nothing', function (): void {
    $exit = Artisan::call('ots:test-each-tenant', ['--tenant' => ['sched-absent']]);

    expect($exit)->toBe(1)
        ->and(ProbeForEachTenantCommand::$ran)->toBe([])
        ->and(Artisan::output())->toContain('[sched-absent]');
});

it('prints no practice name, database name or MySQL account', function (): void {
    // decision 0015 and AGENTS.md rules 11 and 12: a tenant is named by its id
    // and its subdomain in anything a human or a log file reads.
    Artisan::call('ots:test-each-tenant', ['--fail-for' => 'sched-active']);

    $output = Artisan::output();

    expect($output)->toContain('sched-active')
        ->and($output)->not->toContain((string) $this->active->name)
        ->and($output)->not->toContain((string) $this->active->getAttribute('database'))
        ->and($output)->not->toContain((string) $this->active->getAttribute('db_username'));
});

it('leaves no tenant current after the run', function (): void {
    Artisan::call('ots:test-each-tenant');

    expect(Tenant::checkCurrent())->toBeFalse();
});
