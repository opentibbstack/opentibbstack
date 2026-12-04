<?php

declare(strict_types=1);

// This file has no namespace, so the iterator classes below need no use
// statement. Importing a global class from the global namespace is a no-op and
// raises a PHP warning.

/**
 * Proves that only the command allowed to tolerate a failed audit write calls
 * the method that tolerates one (AGENTS.md rule 18, task T-A2).
 *
 * `AuditLog::write()` throws when an entry cannot be written, and the caller is
 * expected to let that failure reach the action it was auditing: a change that
 * commits without its audit entry is exactly what rule 18 forbids.
 *
 * `AuditLog::writeTolerantly()` is the one exception. It swallows a single
 * database error — the audit table does not exist — for a single caller,
 * `ots:migrate-landlord`, which may be the very run that creates that table.
 * Every other failure propagates from it, and every other caller would be
 * quietly deciding that its own audit entry is optional.
 *
 * The allow-list is this file. Whoever adds a second caller has to change it,
 * which puts the question in front of a reviewer. The check runs both ways: a
 * file that calls the method and is not listed fails, and a listed file that no
 * longer calls it fails too, so the list cannot rot into permission nobody
 * needs.
 *
 * A source scan rather than a PHPStan rule, for the same reason as
 * BypassAllowlistTest: phpstan.neon does not analyse skeleton/tests, which is
 * where the tests of the mechanism live.
 */
$repoRoot = dirname(__DIR__, 3);

/**
 * A call to the method, rather than a mention of it in a docblock.
 */
$needle = '->writeTolerantly(';

/**
 * The files allowed to call it, and why each one is on the list.
 *
 * @var array<string, string>
 */
$allowed = [
    // The one caller.
    'packages/core/src/Console/MigrateLandlordCommand.php' => 'may be the run that creates the audit table',

    // The tests of the mechanism, which have to call it to prove what it does
    // and does not tolerate. Listed in the order the walk below returns them.
    'skeleton/tests/Architecture/TolerantAuditWriteAllowlistTest.php' => 'this allow-list',
    'skeleton/tests/Feature/AuditLogTolerantWriteTest.php' => 'proves which failure is tolerated',
];

/**
 * Every PHP file under the repository that could call it: the packages, the
 * application, the tests and the static-analysis rules.
 *
 * @return list<string>
 */
$phpFiles = static function (string $repoRoot): array {
    $roots = [
        $repoRoot.'/packages',
        $repoRoot.'/skeleton/app',
        $repoRoot.'/skeleton/database',
        $repoRoot.'/skeleton/routes',
        $repoRoot.'/skeleton/tests',
        $repoRoot.'/skeleton/tools',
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
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($repoRoot) + 1));
            }
        }
    }

    sort($files);

    return $files;
};

$callers = array_values(array_filter(
    $phpFiles($repoRoot),
    static fn (string $relativePath): bool => str_contains(
        (string) file_get_contents($repoRoot.'/'.$relativePath),
        $needle,
    ),
));

it('is called only by the files allowed to call it', function () use ($callers, $allowed): void {
    expect($callers)->toBe(array_keys($allowed));
});

it('finds files to check', function () use ($phpFiles, $repoRoot): void {
    // Guards the walk itself: a renamed directory must fail here rather than
    // leave the allow-list silently green.
    expect($phpFiles($repoRoot))->not->toBeEmpty();
});
