<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Refuse to run against anything but a MySQL database whose name ends in
     * "_testing".
     *
     * This runs after the application is created but before any test trait is
     * set up, so it trips before RefreshDatabase, a migration or any query can
     * touch the database. It is the last line of defence against a test run
     * wiping a development or production database.
     */
    protected function setUpTraits(): array
    {
        $this->guardTestDatabase();

        return parent::setUpTraits();
    }

    protected function guardTestDatabase(): void
    {
        $connection = (string) config('database.default');
        $driver = (string) config("database.connections.{$connection}.driver");
        $database = (string) config("database.connections.{$connection}.database");

        if ($driver !== 'mysql') {
            throw new RuntimeException(
                "Refusing to run tests: the default connection [{$connection}] uses driver [{$driver}], not mysql."
            );
        }

        if (! str_ends_with($database, '_testing')) {
            throw new RuntimeException(
                "Refusing to run tests: database [{$database}] does not end in _testing."
            );
        }
    }
}
