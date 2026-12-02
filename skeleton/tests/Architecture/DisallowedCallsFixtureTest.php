<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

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
 */
$skeletonDir = dirname(__DIR__, 2);
$fixtureDir = $skeletonDir.'/tests/StaticAnalysis/Fixtures';

/**
 * Run the fixture analysis once and index the reported bans by file and line.
 *
 * @return array<string, array<int, list<string>>>
 */
function otsFixtureBans(string $skeletonDir): array
{
    static $bans = null;

    if ($bans !== null) {
        return $bans;
    }

    $process = new Process(
        [
            PHP_BINARY,
            'vendor/phpstan/phpstan/phpstan.phar',
            'analyse',
            '--configuration=phpstan-fixtures.neon',
            '--error-format=json',
            '--no-progress',
            '--no-ansi',
        ],
        $skeletonDir,
        // PHPStan switches to its own agent report format, overriding
        // --error-format, when it detects it is running under an AI coding
        // agent. These vars are cleared for the child process so the test
        // always parses the documented json format, whoever runs it.
        [
            'AI_AGENT' => false,
            'CLAUDECODE' => false,
            'CLAUDE_CODE_ENTRYPOINT' => false,
        ],
        null,
        300.0,
    );
    $process->run();

    $decoded = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($decoded) || ! isset($decoded['files']) || ! is_array($decoded['files'])) {
        throw new RuntimeException(
            "PHPStan produced no usable fixture report.\nSTDOUT: {$process->getOutput()}\nSTDERR: {$process->getErrorOutput()}"
        );
    }

    $bans = [];

    foreach ($decoded['files'] as $file => $report) {
        $path = otsNormalisePath((string) $file);

        foreach ($report['messages'] ?? [] as $message) {
            $identifier = (string) ($message['identifier'] ?? '');

            // Everything the ban file reports is identified ots.*. The fixtures
            // also trip a few unrelated PHPStan errors on purpose (mcrypt_* no
            // longer exists in PHP 8.4), and those are not this test's business.
            if (! str_starts_with($identifier, 'ots.')) {
                continue;
            }

            $bans[$path][(int) $message['line']][] = $identifier;
        }
    }

    return $bans;
}

function otsNormalisePath(string $path): string
{
    $real = realpath($path);

    return str_replace('\\', '/', $real === false ? $path : $real);
}

/**
 * Read the "// EXPECT: <identifier>" markers out of the banned fixtures.
 *
 * @return array<string, array{0: string, 1: int, 2: string}>
 */
function otsExpectedBans(string $fixtureDir): array
{
    $expected = [];

    foreach (otsFixtureFiles($fixtureDir.'/Banned') as $file) {
        $path = otsNormalisePath($file);
        $lines = file($file, FILE_IGNORE_NEW_LINES);

        if ($lines === false) {
            throw new RuntimeException("Cannot read fixture [{$file}].");
        }

        foreach ($lines as $index => $line) {
            if (preg_match('~//\s*EXPECT:\s*(\S+)~', $line, $match) !== 1) {
                continue;
            }

            $lineNumber = $index + 1;
            $name = basename($file).':'.$lineNumber.' reports '.$match[1];
            $expected[$name] = [$path, $lineNumber, $match[1]];
        }
    }

    if ($expected === []) {
        throw new RuntimeException("No EXPECT markers found under [{$fixtureDir}/Banned].");
    }

    return $expected;
}

/**
 * @return list<string>
 */
function otsFixtureFiles(string $directory): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $entry) {
        if ($entry instanceof SplFileInfo && $entry->getExtension() === 'php') {
            $files[] = $entry->getPathname();
        }
    }

    sort($files);

    return $files;
}

it('reports every banned call in the fixtures', function (string $file, int $line, string $identifier) use ($skeletonDir): void {
    $reported = otsFixtureBans($skeletonDir)[$file][$line] ?? [];

    expect($reported)->toContain($identifier);
})->with(otsExpectedBans($fixtureDir));

it('reports nothing in the paths where the bans are allowed', function (string $file) use ($skeletonDir): void {
    $reported = otsFixtureBans($skeletonDir)[otsNormalisePath($file)] ?? [];

    expect($reported)->toBe([]);
})->with(function () use ($fixtureDir) {
    foreach (otsFixtureFiles($fixtureDir.'/Allowed') as $file) {
        yield basename($file) => $file;
    }
});

it('reports bans only on lines that expect one', function () use ($skeletonDir, $fixtureDir): void {
    $expected = [];

    foreach (otsExpectedBans($fixtureDir) as [$file, $line, $identifier]) {
        $expected[$file][$line][] = $identifier;
    }

    $unexpected = [];

    foreach (otsFixtureBans($skeletonDir) as $file => $lines) {
        foreach ($lines as $line => $identifiers) {
            foreach (array_unique($identifiers) as $identifier) {
                if (! in_array($identifier, $expected[$file][$line] ?? [], true)) {
                    $unexpected[] = basename($file).':'.$line.' '.$identifier;
                }
            }
        }
    }

    expect($unexpected)->toBe([]);
});
