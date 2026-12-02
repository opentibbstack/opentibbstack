<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the landlord database.
     *
     * Empty: the stock Laravel user seed went with the stock users table, and
     * the central identity schema is written in Phase 2. A tenant database is
     * seeded by the tenant-creation command, never from here, and a fresh
     * tenant starts empty.
     */
    public function run(): void
    {
        //
    }
}
