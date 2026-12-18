<?php

declare(strict_types=1);

// This file has no namespace, so the iterator classes below need no use
// statement. Importing a global class from the global namespace is a no-op and
// raises a PHP warning.

/**
 * Proves that only the code allowed to open a tenant write gate maintenance
 * window can name its key (decision 0008, Phase 1 task T10; decision 0019,
 * Phase 2 task T5).
 *
 * A tenant whose state refuses writes refuses every statement but a read. Two
 * windows widen that, inside one closure each, and their permitted sets are
 * disjoint:
 *
 *  - the **schema** window, to the statements a reviewed tenant migration
 *    makes: CREATE, ALTER, DROP and RENAME, an INSERT whose target is the
 *    migrator's own table, a DELETE in its plain single-table form against that
 *    table, and the two literal `SET FOREIGN_KEY_CHECKS` statements Laravel's
 *    MySQL grammar emits;
 *  - the **seeding** window, to one plain `INSERT ... VALUES` into `roles` or
 *    `role_permissions` and nothing else at all — not `role_assignments`, and no
 *    DDL.
 *
 * Never UPDATE, never a multi-table DELETE, never a verb neither job needs,
 * never a multi-statement string, and never anything at all for an active
 * tenant, which the gate does not restrict.
 *
 * Two jobs need one each: running the tenant migrations, which happens inside a
 * tenant that is still `suspended` because it is being created and inside a
 * `read-only` tenant that `ots:migrate-tenants` covers by default; and seeding
 * a new practice's built-in roles, which happens inside that same suspended
 * tenant at `CreateTenant` step 7.
 *
 * The allow-list is this file, in the shape `BypassAllowlistTest` already uses
 * and for the same reasons: whoever adds a second caller has to change it, which
 * puts the question in front of a reviewer; the check runs both ways, so an
 * allowance nobody uses fails too; and it is a source scan rather than a PHPStan
 * rule because `phpstan.neon` does not analyse `skeleton/tests`, which is where
 * a convenient second caller would be most tempting.
 */
$repoRoot = dirname(__DIR__, 3);

/**
 * The files allowed to name the maintenance key, and why each one is on the
 * list.
 *
 * @var array<string, string>
 */
$allowed = [
    // The mechanism itself.
    'packages/core/src/Tenancy/TenantMaintenanceKey.php' => 'the key',
    'packages/core/src/Tenancy/TenantWriteGate.php' => 'the gate that takes one',

    // The two callers, one purpose each.
    'packages/core/src/Tenancy/TenantMigrations.php' => 'runs the tenant migrations',
    'packages/core/src/Tenancy/SeedTenantDefaults.php' => 'seeds a new tenant\'s built-in roles (decision 0019)',

    // Proves what the seeding key permits. The schema window can be proved
    // through a fixture migration, because TenantMigrations runs whatever SQL a
    // migration holds; the seeding window has no such indirection, because
    // SeedTenantDefaults writes two fixed statements. So the bound is proved by
    // opening the window in a test, which is a line in this reviewed list
    // rather than a seam in shipped code — the entry BypassAllowlistTest
    // already carries for StatementPolicyTest.
    'skeleton/tests/Feature/TenantSeedWindowTest.php' => 'proves what the seeding key permits',

    // This allow-list, which names the type in order to scan for it.
    'skeleton/tests/Architecture/TenantMaintenanceAllowlistTest.php' => 'this allow-list',
];

/**
 * Every PHP file under the repository that could name the key: the packages, the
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
 * The files that name the maintenance key or call during().
 *
 * @return list<string>
 */
$namesTheKey = (static function (array $files, string $repoRoot): array {
    $pattern = '~\bTenantMaintenanceKey\b|->\s*during\s*\(~';

    return array_values(array_filter(
        $files,
        static fn (string $file): bool => preg_match(
            $pattern,
            (string) file_get_contents($repoRoot.'/'.$file),
        ) === 1,
    ));
})($scannedFiles, $repoRoot);

it('finds files to scan for the maintenance key', function () use ($scannedFiles): void {
    // A broken filter or a renamed directory must fail here rather than leave
    // the allow-list check silently green.
    expect($scannedFiles)->not->toBeEmpty();
});

it('lets only the allowed files name the maintenance key', function () use ($namesTheKey, $allowed): void {
    $expected = array_keys($allowed);
    sort($expected);

    expect($namesTheKey)->toBe($expected);
});

it('keeps no maintenance allowance nobody uses', function (string $file) use ($repoRoot, $namesTheKey): void {
    expect($repoRoot.'/'.$file)->toBeFile()
        ->and($namesTheKey)->toContain($file);
})->with(array_combine(
    array_keys($allowed),
    array_map(static fn (string $file): array => [$file], array_keys($allowed)),
));
