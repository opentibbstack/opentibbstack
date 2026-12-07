<?php

declare(strict_types=1);

use Tests\Isolation\IsolationRegistry;
use Tests\Isolation\TenantModelDiscovery;

/*
 * No tenant model without an isolation case (Phase 1 deliverable 9, task T7;
 * AGENTS.md rule 9: "Every feature that touches tenant data ships with a test
 * proving tenant A cannot see or change tenant B's data").
 *
 * Decision 0014 section 1 fixes where a tenant model lives, so the question is
 * answerable by scanning two namespaces. There are no tenant models yet — the
 * first arrive in Phase 2 — which is exactly why the detector is proved against
 * a fixture here as well as run against the real tree. A detector that could
 * only ever return an empty list would be worth nothing on the day it matters.
 */

it('has an isolation case for every tenant model in the source tree', function (): void {
    $missing = TenantModelDiscovery::missing(
        TenantModelDiscovery::realRoots(),
        IsolationRegistry::coveredTenantModels(),
    );

    if ($missing !== []) {
        $this->fail(
            "These tenant models have no isolation case:\n - ".implode("\n - ", $missing)
            ."\n\nEvery feature that touches tenant data ships with a test proving tenant A cannot see or change "
            .'tenant B\'s data (AGENTS.md rule 9). Add an isolation case for each model and list it in '
            .'Tests\Isolation\IsolationRegistry::coveredTenantModels().',
        );
    }

    expect($missing)->toBe([]);
});

it('holds no coverage for a tenant model that no longer exists', function (): void {
    // The list is checked both ways, so it cannot rot into coverage for a model
    // somebody deleted — which would read as proof that something is tested.
    $stale = TenantModelDiscovery::stale(
        TenantModelDiscovery::realRoots(),
        IsolationRegistry::coveredTenantModels(),
    );

    expect($stale)->toBe([]);
});

it('scans the namespaces decision 0014 puts tenant models in', function (): void {
    $roots = TenantModelDiscovery::realRoots();

    expect($roots)->not->toBe([])
        ->and($roots[0])->toEndWith('packages/core/src/Models/Tenant');
});

it('reports a tenant model that has no isolation case', function (): void {
    // The fixture, with an empty covered list: this is the detector doing the
    // one thing it exists for, proved today rather than in Phase 2.
    $fixtureRoot = dirname(__DIR__, 2).'/Architecture/Fixtures/Isolation/TenantModels';

    expect(is_dir($fixtureRoot))->toBeTrue();

    $missing = TenantModelDiscovery::missing([$fixtureRoot], []);

    expect($missing)->toBe([
        'OpenTibbStack\Modules\IsolationFixture\Models\Tenant\UnregisteredRecord',
    ]);
});

it('reports nothing for the same fixture once it is listed as covered', function (): void {
    $fixtureRoot = dirname(__DIR__, 2).'/Architecture/Fixtures/Isolation/TenantModels';

    $covered = ['OpenTibbStack\Modules\IsolationFixture\Models\Tenant\UnregisteredRecord'];

    expect(TenantModelDiscovery::missing([$fixtureRoot], $covered))->toBe([])
        ->and(TenantModelDiscovery::stale([$fixtureRoot], $covered))->toBe([]);
});
