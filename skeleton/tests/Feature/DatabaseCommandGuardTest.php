<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use OpenTibbStack\Core\Console\BlockedLaravelDatabaseCommand;

/**
 * Proves the Laravel database commands OTS disables cannot be run, and that the
 * OTS replacements target the landlord side only.
 *
 * `php artisan migrate` on a one-database-per-tenant app takes the default
 * connection and the whole migrations directory. Today it would run nothing;
 * once tenant migrations exist it would try to create tenant tables in the
 * landlord database. Blocking it is cheaper than remembering not to type it.
 *
 * db:wipe and schema:dump are blocked for a different reason: db:wipe drops
 * every table on a connection, which includes the append-only audit log
 * (AGENTS.md rule 20), and schema:dump squashes the schema into a file that
 * then runs in place of the migrations, losing the landlord and tenant split.
 */
it('refuses every blocked Laravel database command', function (string $command): void {
    $exitCode = Artisan::call($command);

    // Artisan::output() drains the buffer, so it is read once per call.
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('is disabled in OTS');
})->with(array_keys(BlockedLaravelDatabaseCommand::blocked()));

it('says what to run instead where there is something to run', function (string $command, string $replacement): void {
    Artisan::call($command);

    // The replacement text is matched on its first clause, so a reflowed
    // message in the command does not break the test.
    expect(Artisan::output())->toContain(explode(',', $replacement)[0]);
})->with(function () {
    foreach (BlockedLaravelDatabaseCommand::blocked() as $command => $blocked) {
        if ($blocked['replacement'] === null) {
            continue;
        }

        yield $command => [$command, $blocked['replacement']];
    }
});

it('explains why a command with no replacement is gone', function (): void {
    Artisan::call('schema:dump');

    expect(Artisan::output())->toContain('squashed schema')
        ->and(Artisan::output())->not->toContain('Run ');
});

it('refuses a blocked command typed with the real options', function (string $command): void {
    // Symfony binds the input while it resolves the command, before the command
    // can ignore a validation error, so the replacement has to carry the real
    // command's options. Without that, these fail with "option does not exist"
    // and the developer never sees what to run instead.
    $exitCode = Artisan::call($command);

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain('is disabled in OTS');
})->with([
    'migrate --force --seed',
    'migrate:fresh --force',
    'migrate:rollback --step=1',
    'migrate:status --pending',
    'migrate:refresh --force',
    'migrate:reset --force',
    'migrate:install --database=landlord',
    'db:wipe --force --drop-views',
    'schema:dump --prune',
]);

it('carries the real command options on every replacement', function (string $name, string $real): void {
    $replacement = Artisan::all()[$name];

    $expected = array_keys(app($real)->getNativeDefinition()->getOptions());
    $actual = array_keys($replacement->getNativeDefinition()->getOptions());

    sort($expected);
    sort($actual);

    expect($actual)->toBe($expected);
})->with(function () {
    foreach (BlockedLaravelDatabaseCommand::blocked() as $name => $blocked) {
        yield $name => [$name, $blocked['command']];
    }
});

it('registers the OTS migration commands', function (string $command): void {
    expect(Artisan::all())->toHaveKey($command);
})->with([
    'ots:migrate-landlord',
    'ots:migrate-landlord-status',
    'ots:migrate-landlord-rollback',
    'ots:make-migration',
]);

it('refuses ots:make-migration without a side', function (): void {
    $exitCode = Artisan::call('ots:make-migration', ['name' => 'create_example_table']);

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain('exactly one of --landlord or --tenant');
});

it('refuses ots:make-migration with both sides', function (): void {
    $exitCode = Artisan::call('ots:make-migration', [
        'name' => 'create_example_table',
        '--landlord' => true,
        '--tenant' => true,
    ]);

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain('exactly one of --landlord or --tenant');
});

it('writes a new migration into the side it was given', function (string $option, string $folder): void {
    $name = 'create_migration_folder_probe_table';

    expect(Artisan::call('ots:make-migration', ['name' => $name, '--'.$option => true]))->toBe(0);

    $created = (array) glob(database_path('migrations/'.$folder.'/*_'.$name.'.php'));

    try {
        expect($created)->toHaveCount(1)
            ->and((array) glob(database_path('migrations/*_'.$name.'.php')))->toBe([]);
    } finally {
        foreach ($created as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
})->with([
    'landlord' => ['landlord', 'landlord'],
    'tenant' => ['tenant', 'tenant'],
]);
