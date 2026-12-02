<?php

declare(strict_types=1);

use Tests\Architecture\Support\PhpstanFixtureRun;

/**
 * Proves the two custom architecture rules from decision 0014 are reported, and
 * that neither of them is wider than it is meant to be.
 *
 * The fixtures in tests/Architecture/Fixtures/Phpstan break the rules on
 * purpose. Each offending line carries a "// EXPECT: <identifier>" comment. This
 * test runs PHPStan over them with phpstan-architecture-fixtures.neon (which
 * includes the same rule file the real analysis uses) and checks that:
 *
 *  - every EXPECT line is reported with that identifier;
 *  - Allowed/ and Targets.php report nothing, which is what proves the
 *    ots.landlordTenantMix exemption for OpenTibbStack\Core\Tenancy and the
 *    published surface a module may use from another module;
 *  - no line is reported without a matching EXPECT comment, so neither rule can
 *    silently widen.
 *
 * Allowed/TenancyMixesSides.php and the MixesSidesOutsideTenancy fixture in
 * Banned/LandlordTenantMix.php are the same class body in two namespaces: the
 * first must stay unreported and the second must be reported, so the exemption
 * is proved from both sides.
 */
$skeletonDir = dirname(__DIR__, 2);
$fixtureDir = $skeletonDir.'/tests/Architecture/Fixtures/Phpstan';
$config = 'phpstan-architecture-fixtures.neon';

it('reports every architecture rule broken in the fixtures', function (string $file, int $line, string $identifier) use ($skeletonDir, $config): void {
    $reported = PhpstanFixtureRun::bans($skeletonDir, $config)[$file][$line] ?? [];

    expect($reported)->toContain($identifier);
})->with(PhpstanFixtureRun::expectedBans($fixtureDir.'/Banned'));

it('reports nothing for the allowed fixtures and the dependency targets', function (string $file) use ($skeletonDir, $config): void {
    $reported = PhpstanFixtureRun::bans($skeletonDir, $config)[PhpstanFixtureRun::normalisePath($file)] ?? [];

    expect($reported)->toBe([]);
})->with(function () use ($fixtureDir) {
    foreach ([...PhpstanFixtureRun::phpFiles($fixtureDir.'/Allowed'), $fixtureDir.'/Targets.php'] as $file) {
        yield basename($file) => $file;
    }
});

it('reports architecture rules only on lines that expect one', function () use ($skeletonDir, $fixtureDir, $config): void {
    expect(PhpstanFixtureRun::unexpectedBans($skeletonDir, $config, [$fixtureDir.'/Banned']))->toBe([]);
});
