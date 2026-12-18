<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use OpenTibbStack\Core\Enums\TenantState;
use OpenTibbStack\Core\Exceptions\TenantWriteRefused;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;
use OpenTibbStack\Core\Models\Tenant\Role;
use OpenTibbStack\Core\Tenancy\CreateTenant;
use Tests\Support\CreatesTenantsForReal;
use Tests\Support\RefreshesLandlordDatabase;
use Tests\Support\TenantRoleRowsInTests;

/*
 * A role name never reaches a log line, an exception message, an audit entry or
 * a context bag (Phase 2 task T4, Max's rule for the plain `roles.name`).
 *
 * `roles.name` is classified plain, with a residual stated in the migration: the
 * three built-in names are code constants, but a custom role name is free text a
 * practice admin typed, so it can hold a person's name. Max accepted that for
 * Phase 2 on one condition — the value stays in its row. Identify a role by `id`
 * in anything a human or a log file reads.
 *
 * This file is that condition, asserted on every path task T4 ships: the grant
 * reader, the write gate's refusal and its audit entry. It also asserts the one
 * known gap as a gap, because a gap nobody wrote down is a gap nobody closes.
 *
 * The first writer's own paths — seeding's refusals, its audit entries and its
 * driver-exception catch — are asserted where that writer is, in
 * `tests/Feature/TenantSeedingTest.php`, against the three built-in names.
 */

uses(RefreshesLandlordDatabase::class, CreatesTenantsForReal::class);

beforeEach(function (): void {
    $this->prepareRealTenantCreation();
});

afterEach(function (): void {
    $this->cleanUpRealTenants();
});

/**
 * A role name that cannot be mistaken for anything else in a message, and that
 * is not a person's name — not even an invented one (AGENTS.md rule 11).
 */
const ROLE_NAME_PROBE = 'role-name-that-must-not-appear';

it('reports a dead grant without naming the role', function (): void {
    $tenant = app(CreateTenant::class)->create('Role Leak Practice', 'roleleak');
    $tenant->makeCurrent();

    $role = TenantRoleRowsInTests::role(ROLE_NAME_PROBE);
    TenantRoleRowsInTests::grant($role, 'module.gone.away');

    $lines = [];

    Log::listen(static function (object $message) use (&$lines): void {
        /** @var object{message: string, context: array<string, mixed>} $message */
        $lines[] = $message->message.' '.json_encode($message->context);
    });

    expect($role->grantedPermissionNames())->toBe([]);

    // One line, and the role is in it by id. `RoleGrants` never reads
    // `roles.name` at all, which is the structural half of this guarantee: there
    // is no name in scope to leak.
    expect($lines)->toHaveCount(1)
        ->and($lines[0])->not->toContain(ROLE_NAME_PROBE)
        ->and($lines[0])->toContain('"role_id":'.$role->getKey());
});

it('refuses a write to a read-only practice without naming the role, in the exception or the audit entry', function (): void {
    $tenant = app(CreateTenant::class)->create('Role Leak Practice', 'roleleak');
    $tenant->makeCurrent();

    $tenant->forceFill(['state' => TenantState::ReadOnly]);
    $tenant->save();
    $tenant->makeCurrent();

    $lines = [];

    Log::listen(static function (object $message) use (&$lines): void {
        /** @var object{message: string, context: array<string, mixed>} $message */
        $lines[] = $message->message.' '.json_encode($message->context);
    });

    $role = new Role;
    $role->forceFill(['name' => ROLE_NAME_PROBE, 'built_in' => false]);

    $refusal = null;

    try {
        $role->save();
    } catch (TenantWriteRefused $thrown) {
        $refusal = $thrown;
    }

    expect($refusal)->not->toBeNull();

    // The gate reports the statement, not its bindings: an Eloquent insert sends
    // the values as bindings, so the sanitised SQL the refusal carries holds
    // placeholders. The connection also masks bindings in exception messages
    // (task T12b), so neither the refusal nor anything chained onto it can carry
    // the row.
    expect($refusal?->getMessage())->not->toContain(ROLE_NAME_PROBE);

    foreach ($lines as $line) {
        expect($line)->not->toContain(ROLE_NAME_PROBE);
    }

    // And the audit entry the refusal writes: every encrypted column is read back
    // decrypted here, which is the only way to assert that the plaintext is not
    // in it (decision 0016).
    $entries = AuditEntry::query()->get();

    expect($entries)->not->toBeEmpty();

    foreach ($entries as $entry) {
        expect($entry->action)->not->toContain(ROLE_NAME_PROBE)
            ->and($entry->subject_type)->not->toContain(ROLE_NAME_PROBE)
            ->and((string) $entry->subject_id)->not->toContain(ROLE_NAME_PROBE)
            ->and((string) $entry->reason)->not->toContain(ROLE_NAME_PROBE)
            ->and((string) $entry->actor_label)->not->toContain(ROLE_NAME_PROBE)
            ->and(json_encode($entry->context))->not->toContain(ROLE_NAME_PROBE);
    }
});

it('leaks a colliding role name through the driver\'s own duplicate-key message, which is a gap and is recorded as one', function (): void {
    $tenant = app(CreateTenant::class)->create('Role Leak Practice', 'roleleak');
    $tenant->makeCurrent();

    TenantRoleRowsInTests::role(ROLE_NAME_PROBE);

    $second = new Role;
    $second->forceFill(['name' => ROLE_NAME_PROBE, 'built_in' => false]);

    $collision = null;

    try {
        $second->save();
    } catch (QueryException $thrown) {
        $collision = $thrown;
    }

    // MySQL puts the duplicate value into its own message — `Duplicate entry
    // '...' for key 'roles.roles_name_unique'` — and that is the driver's
    // message, not a binding, so `mask_bindings_in_exception_messages` does not
    // touch it.
    //
    // Nothing in core catches, logs or rethrows this exception, so no code path
    // turns it into a leak. The first writer, task T5's `SeedTenantDefaults`,
    // owes the catch and has it: every `QueryException` from either role table
    // becomes a `TenantSeedingRefused` carrying `DriverDiagnosis`'s codes and
    // nothing else, which `TenantSeedingTest` proves on the chain. What stays
    // open is the shape asserted here — an Eloquent save straight onto the model
    // by application code, which no writer stands in front of — and it is
    // asserted so the gap cannot be mistaken for a guarantee (AGENTS.md rule 27:
    // assert the gap, never weaken the test).
    expect($collision)->not->toBeNull()
        ->and($collision?->getMessage())->toContain(ROLE_NAME_PROBE);
});
