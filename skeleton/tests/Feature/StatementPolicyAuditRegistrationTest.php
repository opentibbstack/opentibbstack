<?php

declare(strict_types=1);

use OpenTibbStack\Core\Database\StatementPolicy;
use OpenTibbStack\Core\Enums\StatementVerb;
use OpenTibbStack\Core\Models\Landlord\AuditEntry;

/*
 * The audit table is protected from the moment the application boots (AGENTS.md
 * rule 20, task T-A2).
 *
 * Task T-A1 shipped the policy with nothing registered; this is the test that
 * the registration arrived. It runs without a database on purpose: a table that
 * is only protected once something has queried it is not protected.
 *
 * The Feature suite is already bound to Tests\TestCase, so this file needs no
 * uses() of its own; what it must not do is add the landlord-refresh trait,
 * which would query the database this test is about.
 */

it('protects the landlord audit table as append-only', function (): void {
    $rules = app(StatementPolicy::class)->rules();

    $rule = collect($rules)->firstWhere('table', AuditEntry::TABLE);

    expect($rule)->not->toBeNull()
        ->and($rule->allowedVerbs)->toBe([StatementVerb::Select, StatementVerb::Insert]);
});

it('protects nothing else yet', function (): void {
    // The per-tenant audit table joins it in Phase 4. Until then this records
    // what is on the list, so adding a table is a visible change.
    expect(array_map(
        static fn (object $rule): string => $rule->table,
        app(StatementPolicy::class)->rules(),
    ))->toBe([AuditEntry::TABLE]);
});

it('registers the table by the name the model and the migration both use', function (): void {
    expect(AuditEntry::TABLE)->toBe('landlord_audit')
        ->and((new AuditEntry)->getTable())->toBe(AuditEntry::TABLE);
});
