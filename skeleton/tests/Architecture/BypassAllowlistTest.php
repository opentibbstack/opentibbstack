<?php

declare(strict_types=1);

// This file has no namespace, so the iterator classes below need no use
// statement. Importing a global class from the global namespace is a no-op and
// raises a PHP warning.

/**
 * Proves that only the code allowed to widen the statement policy can name a
 * bypass key (AGENTS.md rule 20, task T-A1).
 *
 * A protected table accepts a plain SELECT and a plain INSERT and nothing else.
 * StatementPolicy::bypass() widens that, for one named purpose, to that
 * purpose's verbs — never to UPDATE, DELETE, REPLACE or TRUNCATE, and never to
 * a second statement, an upsert, dynamic SQL or dropping a schema. Three jobs
 * need it: migrating a protected table into existence, dropping it between
 * tests, and dropping a throwaway tenant database a test created — the last of
 * which is the one purpose that permits `DROP DATABASE`, in the testing
 * environment only, for one statement shape naming one database name pattern
 * (task T9b).
 *
 * The allow-list is this file. Whoever adds a fourth caller has to change it,
 * which puts the question in front of a reviewer rather than leaving the
 * widening to be noticed later. The check runs both ways: a file that names a
 * key and is not listed fails, and a listed file that no longer names one fails
 * too, so the list cannot rot into permission nobody needs.
 *
 * This is a source scan rather than a PHPStan rule on purpose. phpstan.neon
 * analyses app, tools and the package sources; it does not analyse
 * skeleton/tests, which is where the test harness that holds the second key
 * lives. A rule there would be blind to exactly the half most likely to grow a
 * convenient third caller.
 */
$repoRoot = dirname(__DIR__, 3);

/**
 * The files allowed to name a bypass key, and why each one is on the list.
 *
 * @var array<string, string>
 */
$allowed = [
    // The mechanism itself.
    'packages/core/src/Database/BypassKey.php' => 'the key',
    'packages/core/src/Database/StatementPolicy.php' => 'the policy that takes one',
    'packages/core/src/Enums/BypassPurpose.php' => 'the purposes a key can carry',

    // The three callers.
    'packages/core/src/Console/LandlordMigrations.php' => 'runs the landlord migrations',
    'skeleton/tests/Support/RefreshesLandlordDatabase.php' => 'rebuilds a test database',
    'packages/core/src/Database/TestTenantDatabaseTeardown.php' => 'drops a throwaway tenant database',

    // The tests of the mechanism, which have to hold a key to prove what one
    // does and does not permit.
    'packages/core/tests/Unit/StatementPolicyTest.php' => 'proves what a key permits',
    'skeleton/tests/Architecture/BypassAllowlistTest.php' => 'this allow-list',
];

/**
 * Every PHP file under the repository that could name a key: the packages, the
 * application, the tests and the static-analysis rules.
 *
 * @return list<string>
 */
$scannedFiles = (static function (string $repoRoot): array {
    $roots = [
        $repoRoot.'/packages',
        $repoRoot.'/skeleton/app',
        $repoRoot.'/skeleton/tests',
        $repoRoot.'/skeleton/tools',
        $repoRoot.'/skeleton/database',
    ];

    $skipped = ['vendor', 'node_modules', '.git'];
    $files = [];

    foreach ($roots as $root) {
        if (! is_dir($root)) {
            continue;
        }

        $directories = new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS);

        $filtered = new RecursiveCallbackFilterIterator(
            $directories,
            static fn (SplFileInfo $file): bool => ! $file->isDir() || ! in_array($file->getFilename(), $skipped, true),
        );

        foreach (new RecursiveIteratorIterator($filtered) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($repoRoot) + 1));
            }
        }
    }

    sort($files);

    return $files;
})($repoRoot);

/**
 * The files that name a bypass key or call bypass().
 *
 * @return list<string>
 */
$namesAKey = (static function (array $files, string $repoRoot): array {
    $pattern = '~\bBypassKey\b|\bBypassPurpose\b|->\s*bypass\s*\(~';

    return array_values(array_filter(
        $files,
        static fn (string $file): bool => preg_match(
            $pattern,
            (string) file_get_contents($repoRoot.'/'.$file),
        ) === 1,
    ));
})($scannedFiles, $repoRoot);

it('finds files to scan', function () use ($scannedFiles): void {
    // A broken filter or a renamed directory must fail here rather than leave
    // the allow-list check silently green.
    expect($scannedFiles)->not->toBeEmpty();
});

it('lets only the allowed files name a bypass key', function () use ($namesAKey, $allowed): void {
    $expected = array_keys($allowed);
    sort($expected);

    // The scan is sorted by path, so the comparison is on paths and not on the
    // order the allow-list happens to be written in.
    expect($namesAKey)->toBe($expected);
});

it('keeps no allowance nobody uses', function (string $file) use ($repoRoot, $namesAKey): void {
    expect($repoRoot.'/'.$file)->toBeFile()
        ->and($namesAKey)->toContain($file);
})->with(array_combine(
    array_keys($allowed),
    array_map(static fn (string $file): array => [$file], array_keys($allowed)),
));
