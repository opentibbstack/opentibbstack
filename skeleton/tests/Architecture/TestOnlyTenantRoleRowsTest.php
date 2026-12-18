<?php

declare(strict_types=1);

// This file has no namespace, so the iterator classes below need no use
// statement. Importing a global class from the global namespace is a no-op and
// raises a PHP warning.

/**
 * Proves the role-row test fixture stays a test fixture (Phase 2 task T4).
 *
 * `Tests\Support\TenantRoleRowsInTests` writes roles, grants and assignments so
 * that a test has something to read, refuse or fail to see across a tenant
 * boundary. It writes **no audit entry** (AGENTS.md rule 18) and checks **no
 * permission name** against the registry, because several tests need a row
 * holding a name the installed code does not offer.
 *
 * That makes it the wrong thing for shipped code to reach for, and the right
 * thing for a test. The real writer arrives in task T5, with its audit entry, its
 * registry check and the maintenance-window purpose proposal 0005 has to grant it
 * first.
 *
 * The scan is this file, in the shape `BypassAllowlistTest` and
 * `TenantMaintenanceAllowlistTest` already use: a file-based check that needs no
 * database and no booted application, and that runs where `phpstan.neon` does not
 * look — it does not analyse `skeleton/tests`, which is where the fixture lives.
 */
$repoRoot = dirname(__DIR__, 3);

/**
 * The directories that hold shipped code: the packages and the application. A
 * reference to the fixture from any of them is the failure this test exists for.
 *
 * `skeleton/tests` is deliberately not scanned — that is where the fixture
 * belongs — and neither is `skeleton/database`, whose migrations are schema and
 * name no test class.
 *
 * @return list<string>
 */
$shippedFiles = (static function (string $repoRoot): array {
    $roots = [
        $repoRoot.'/packages',
        $repoRoot.'/skeleton/app',
        $repoRoot.'/skeleton/database',
        $repoRoot.'/skeleton/routes',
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

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator($filtered) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = str_replace('\\', '/', $file->getPathname());
            }
        }
    }

    sort($files);

    return $files;
})($repoRoot);

it('finds shipped code to scan', function () use ($shippedFiles): void {
    // Without this the scan below could pass by finding no files at all.
    expect(count($shippedFiles))->toBeGreaterThan(50);
});

it('is named by no shipped file', function () use ($shippedFiles, $repoRoot): void {
    $offenders = [];

    foreach ($shippedFiles as $file) {
        $contents = file_get_contents($file);

        if ($contents !== false && str_contains($contents, 'TenantRoleRowsInTests')) {
            $offenders[] = str_replace(str_replace('\\', '/', $repoRoot).'/', '', $file);
        }
    }

    expect($offenders)->toBe([]);
});

it('exists where a test can reach it, and nowhere else', function () use ($repoRoot): void {
    expect($repoRoot.'/skeleton/tests/Support/TenantRoleRowsInTests.php')->toBeFile()
        ->and($repoRoot.'/packages/core/src/Access/TenantRoleRowsInTests.php')->not->toBeFile();
});
