<?php

declare(strict_types=1);

/**
 * Proves migrations stay split into a landlord folder and a tenant folder
 * (AGENTS.md rule 23).
 *
 * The split is what lets each side run on its own connection: landlord
 * migrations run once, tenant migrations run once per tenant database. A
 * migration left in the root folder belongs to neither side, so no command
 * would run it and nobody would notice until a tenant was missing a table.
 *
 * This is a filesystem test on purpose: it needs no database and no booted
 * application, so it fails fast and it fails on a developer's machine for the
 * same reason it fails in CI.
 */
$migrationsRoot = dirname(__DIR__, 2).'/database/migrations';

/**
 * Every migration file directly inside a folder, sorted, with no recursion.
 *
 * @return list<string>
 */
$filesDirectlyIn = static function (string $directory): array {
    $matches = glob($directory.'/*.php');

    if ($matches === false) {
        return [];
    }

    $files = array_map(static fn (string $path): string => basename($path), $matches);

    sort($files);

    return $files;
};

it('keeps the landlord and tenant migration folders', function (string $folder) use ($migrationsRoot): void {
    expect($migrationsRoot.'/'.$folder)->toBeDirectory();
})->with(['landlord', 'tenant']);

it('has no migration in the root migrations folder', function () use ($migrationsRoot, $filesDirectlyIn): void {
    // A migration here would be run by neither ots:migrate-landlord nor
    // ots:migrate-tenants. Move it into landlord/ or tenant/, or create it with
    // "php artisan ots:make-migration <name> --landlord|--tenant".
    expect($filesDirectlyIn($migrationsRoot))->toBe([]);
});

// Both checks below assert on the list of offenders rather than inside a loop,
// so a folder with no migrations yet — tenant/, until the first tenant model
// lands in Phase 2 — still makes an assertion instead of passing without one.
it('names every migration in Laravel timestamp format', function (string $folder) use ($migrationsRoot, $filesDirectlyIn): void {
    // The migrator sorts by filename, so an off-format name runs in the wrong
    // order rather than failing.
    $offenders = array_values(array_filter(
        $filesDirectlyIn($migrationsRoot.'/'.$folder),
        static fn (string $file): bool => preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]+\.php$/', $file) !== 1,
    ));

    expect($offenders)->toBe([]);
})->with(['landlord', 'tenant']);

it('never names a connection inside a migration', function (string $folder) use ($migrationsRoot, $filesDirectlyIn): void {
    // AGENTS.md rule 5: a tenant database or connection is never named by hand.
    // The command that runs a migration pins the connection; a migration that
    // picks its own would run against the wrong database.
    $offenders = array_values(array_filter(
        $filesDirectlyIn($migrationsRoot.'/'.$folder),
        static fn (string $file): bool => preg_match(
            '/connection\s*\(/',
            (string) file_get_contents($migrationsRoot.'/'.$folder.'/'.$file),
        ) === 1,
    ));

    expect($offenders)->toBe([]);
})->with(['landlord', 'tenant']);

it('has at least one landlord migration', function () use ($migrationsRoot, $filesDirectlyIn): void {
    // Guards the walk itself: an empty or renamed folder must fail here rather
    // than leave the checks above silently green.
    expect($filesDirectlyIn($migrationsRoot.'/landlord'))->not->toBeEmpty();
});
