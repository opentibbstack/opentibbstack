<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ClearsLoginLimits;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Login protection litter (Phase 2 task T18)
|--------------------------------------------------------------------------
|
| The sign-in wait ladders live in Redis and outlive a test by a day, while
| RefreshDatabase and RollsBackLandlordRows restart identity ids at 1. So two
| tests that both sign in as "identity 1" share a ladder, and the second one
| would fail for a reason that has nothing to do with what it is testing — and
| so would the first test of a second `composer check` in a row.
|
| Clearing before each identity test is the same kind of litter removal
| Tests\Support\ClearsMigrationLocks does for the migration lock, with the same
| three limits: only keys under the counters' own prefix, only in the testing
| environment, and only when the Redis client prefix is the suite's own. No
| assertion anywhere is changed by it.
|
| It is declared here rather than in thirty test files so that a test added
| later is covered by the rule rather than by somebody remembering it.
|
*/

uses(ClearsLoginLimits::class)->in('Feature/Identity');

beforeEach(function (): void {
    $this->clearLoginLimits();
})->in('Feature/Identity');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}
