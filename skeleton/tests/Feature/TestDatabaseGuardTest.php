<?php

declare(strict_types=1);

use Tests\TestCase;

/**
 * Proves the guard in Tests\TestCase trips on a database a test run must never
 * touch. The guard itself is protected, so each case drives it through a thin
 * subclass instead of starting a second test run.
 */
function guardFor(array $config): Closure
{
    $case = new class('guard') extends TestCase
    {
        public function runGuard(): void
        {
            $this->guardTestDatabase();
        }
    };

    return function () use ($case, $config): void {
        $original = [];

        foreach ($config as $key => $value) {
            $original[$key] = config($key);
            config([$key => $value]);
        }

        try {
            $case->runGuard();
        } finally {
            config($original);
        }
    };
}

it('refuses a database name that does not end in _testing', function (): void {
    guardFor(['database.connections.landlord.database' => 'ots_landlord'])();
})->throws(RuntimeException::class, 'Refusing to run tests: database [ots_landlord] does not end in _testing.');

it('refuses a default connection that is not mysql', function (): void {
    guardFor([
        'database.default' => 'sqlite',
        'database.connections.sqlite.driver' => 'sqlite',
        'database.connections.sqlite.database' => ':memory:',
    ])();
})->throws(RuntimeException::class, 'uses driver [sqlite], not mysql.');

it('accepts the real test database', function (): void {
    guardFor([])();
})->throwsNoExceptions();
