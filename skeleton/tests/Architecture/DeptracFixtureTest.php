<?php

declare(strict_types=1);

use Tests\Architecture\Support\DeptracFixtureRun;

/**
 * Proves the layer ruleset in deptrac.yaml (decision 0014) actually reports what
 * it bans.
 *
 * The fixtures in tests/Architecture/Fixtures/Deptrac break one layer rule per
 * class, each marked "// EXPECT-VIOLATION: <FromLayer> on <ToLayer>". This test
 * runs Deptrac over them with deptrac-fixtures.yaml and checks that:
 *
 *  - every marked class is reported with that layer pair, so no rule is silently
 *    dropped and no collector regex quietly stops matching;
 *  - nothing else is reported, so a rule cannot silently widen;
 *  - no fixture class is left out of a layer, so the layer map covers every
 *    namespace the fixtures use;
 *  - the layers and the ruleset in deptrac-fixtures.yaml are identical to
 *    deptrac.yaml, so the fixture config cannot drift away from the real one.
 */
$skeletonDir = dirname(__DIR__, 2);
$fixtureDir = $skeletonDir.'/tests/Architecture/Fixtures/Deptrac';

it('reports every layer violation in the fixtures', function (string $expected) use ($skeletonDir): void {
    expect(DeptracFixtureRun::violations($skeletonDir))->toContain($expected);
})->with(DeptracFixtureRun::expectedViolations($fixtureDir));

it('reports no layer violation the fixtures do not expect', function () use ($skeletonDir, $fixtureDir): void {
    $expected = array_values(DeptracFixtureRun::expectedViolations($fixtureDir));

    $unexpected = array_values(array_diff(DeptracFixtureRun::violations($skeletonDir), $expected));

    expect($unexpected)->toBe([]);
});

it('leaves no fixture class outside a layer', function () use ($skeletonDir): void {
    expect(DeptracFixtureRun::report($skeletonDir)['Report']['Uncovered'])->toBe(0);
});

it('keeps the fixture layers and ruleset identical to the real ones', function () use ($skeletonDir): void {
    expect(DeptracFixtureRun::layerDefinition($skeletonDir.'/deptrac-fixtures.yaml'))
        ->toEqual(DeptracFixtureRun::layerDefinition($skeletonDir.'/deptrac.yaml'));
});
