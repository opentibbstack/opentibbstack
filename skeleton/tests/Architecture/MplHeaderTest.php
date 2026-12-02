<?php

declare(strict_types=1);

// This file has no namespace, so the iterator classes below need no use
// statement. Importing a global class from the global namespace is a no-op and
// raises a PHP warning.

/**
 * Proves every framework PHP file carries the MPL 2.0 file header (AGENTS.md
 * section 10, Phase 0 acceptance check 3).
 *
 * This replaces the hand-maintained path list that the full check command used
 * to pass to Pint's header_comment rule. That list had to be extended by hand
 * for every new package, and a package missing from it was silently unchecked.
 * This test walks the directories instead, so a new package or module is
 * covered the moment its first file lands.
 *
 * The expected header is read out of pint-header.json rather than repeated
 * here, so the test and the fixer that adds the header cannot drift apart.
 *
 * The assertion is on the header being present, not on where it sits. Pint's
 * header_comment and declare_strict_types fixers disagree about which comes
 * first, and a file fixed by one then the other can end up with either order.
 * The canonical order is header first, then declare(strict_types=1), which is
 * what CONTRIBUTING.md documents and what the header fixer produces when it
 * runs last.
 *
 * Directories scanned:
 *
 *  - packages/   every OTS package: core, ui and, from Phase 6, each module;
 *  - skeleton/tools/  the OTS static-analysis rules.
 *
 * Files under skeleton/ other than tools/ are not scanned: the skeleton is
 * derived from laravel/laravel, which is MIT, and keeps that notice in
 * skeleton/NOTICE.
 */
$repoRoot = dirname(__DIR__, 3);

$frameworkDirectories = [
    'packages' => $repoRoot.'/packages',
    'skeleton/tools' => $repoRoot.'/skeleton/tools',
];

/**
 * The header block exactly as Pint's header_comment rule writes it.
 */
$expectedHeader = (static function (string $configFile): string {
    $config = json_decode((string) file_get_contents($configFile), true, flags: JSON_THROW_ON_ERROR);

    $header = $config['rules']['header_comment']['header']
        ?? throw new RuntimeException("No header_comment header found in [{$configFile}].");

    $lines = array_map(
        static fn (string $line): string => rtrim(' * '.$line),
        explode("\n", (string) $header),
    );

    return "/*\n".implode("\n", $lines)."\n */";
})($repoRoot.'/pint-header.json');

/**
 * Every PHP file under the given directory, as a path relative to the
 * repository root, skipping dependency and VCS directories.
 *
 * @return list<string>
 */
$phpFilesIn = static function (string $directory) use ($repoRoot): array {
    if (! is_dir($directory)) {
        return [];
    }

    $skipped = ['vendor', 'node_modules', '.git'];

    $directories = new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS);

    $filtered = new RecursiveCallbackFilterIterator(
        $directories,
        static fn (SplFileInfo $file): bool => ! $file->isDir() || ! in_array($file->getFilename(), $skipped, true),
    );

    $files = [];

    foreach (new RecursiveIteratorIterator($filtered) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($repoRoot) + 1));
        }
    }

    sort($files);

    return $files;
};

$frameworkFiles = [];

foreach ($frameworkDirectories as $directory) {
    $frameworkFiles = [...$frameworkFiles, ...$phpFilesIn($directory)];
}

it('carries the MPL 2.0 header', function (string $relativePath) use ($repoRoot, $expectedHeader): void {
    $contents = str_replace("\r\n", "\n", (string) file_get_contents($repoRoot.'/'.$relativePath));

    expect($contents)->toContain($expectedHeader);
})->with(array_combine($frameworkFiles, array_map(static fn (string $f): array => [$f], $frameworkFiles)));

it('scans every framework directory', function (string $directory): void {
    // A directory that stops existing would make the walk above return nothing
    // and the header check pass for no files at all.
    expect($directory)->toBeDirectory();
})->with(array_combine(array_keys($frameworkDirectories), array_map(
    static fn (string $d): array => [$d],
    array_values($frameworkDirectories),
)));

it('finds framework files to check', function () use ($frameworkFiles): void {
    // Guards the walk itself: a broken filter or a renamed directory must fail
    // here rather than leave the header check silently green.
    expect($frameworkFiles)->not->toBeEmpty();
});
