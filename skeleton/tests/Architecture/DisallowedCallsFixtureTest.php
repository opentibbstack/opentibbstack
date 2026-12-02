<?php

declare(strict_types=1);

use Tests\Architecture\Support\PhpstanFixtureRun;

/**
 * Proves every banned call in phpstan-disallowed.neon is actually reported.
 *
 * The fixtures in tests/StaticAnalysis/Fixtures contain the banned calls. Each
 * banned line carries a "// EXPECT: <identifier>" comment. This test runs
 * PHPStan over the fixtures with phpstan-fixtures.neon (which includes the same
 * ban file the real analysis uses) and checks that:
 *
 *  - every EXPECT line is reported with that identifier, so no ban is silently
 *    dropped or misconfigured;
 *  - the two Allowed/ fixtures report no ban at all, so the allowIn paths for
 *    the encryption service and the database helpers really do allow;
 *  - no ban is reported on a line without a matching EXPECT comment, so a ban
 *    cannot silently widen.
 *
 * The run itself lives in Support/PhpstanFixtureRun.php, shared with the
 * architecture-rule fixtures in ArchitectureRulesFixtureTest.php.
 */
$skeletonDir = dirname(__DIR__, 2);
$fixtureDir = $skeletonDir.'/tests/StaticAnalysis/Fixtures';
$config = 'phpstan-fixtures.neon';

it('reports every banned call in the fixtures', function (string $file, int $line, string $identifier) use ($skeletonDir, $config): void {
    $reported = PhpstanFixtureRun::bans($skeletonDir, $config)[$file][$line] ?? [];

    expect($reported)->toContain($identifier);
})->with(PhpstanFixtureRun::expectedBans($fixtureDir.'/Banned'));

it('reports nothing in the paths where the bans are allowed', function (string $file) use ($skeletonDir, $config): void {
    $reported = PhpstanFixtureRun::bans($skeletonDir, $config)[PhpstanFixtureRun::normalisePath($file)] ?? [];

    expect($reported)->toBe([]);
})->with(function () use ($fixtureDir) {
    foreach (PhpstanFixtureRun::phpFiles($fixtureDir.'/Allowed') as $file) {
        yield basename($file) => $file;
    }
});

it('reports bans only on lines that expect one', function () use ($skeletonDir, $fixtureDir, $config): void {
    expect(PhpstanFixtureRun::unexpectedBans($skeletonDir, $config, [$fixtureDir.'/Banned']))->toBe([]);
});
