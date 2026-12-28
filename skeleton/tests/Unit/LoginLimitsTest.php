<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use OpenTibbStack\Core\Identity\LoginLimits;

/*
 * How many attempts are free before a wait starts (MASTERPLAN Phase 2
 * deliverable 14, decision 0027, task T18).
 *
 * Two settings, refused and never clamped, in the shape `SessionDeadlinesTest`
 * and `SessionConfigRulesTest` set for the two session deadlines: these decide
 * how many guesses somebody gets at a credential that reaches medical records,
 * and a platform that quietly allowed five where an operator wrote fifty would be
 * a platform whose security setting is whatever the code felt like.
 */

function t18Limits(mixed $password = null, mixed $factor = null): LoginLimits
{
    return new LoginLimits(new Repository([
        'ots' => [
            'login_password_free_attempts' => $password,
            'login_factor_free_attempts' => $factor,
        ],
    ]));
}

it('falls back to the shipped defaults when nothing is configured', function (): void {
    expect(t18Limits()->passwordFreeAttempts())->toBe(LoginLimits::DEFAULT_PASSWORD_FREE_ATTEMPTS)
        ->and(t18Limits()->factorFreeAttempts())->toBe(LoginLimits::DEFAULT_FACTOR_FREE_ATTEMPTS)
        ->and(LoginLimits::DEFAULT_PASSWORD_FREE_ATTEMPTS)->toBe(5)
        ->and(LoginLimits::DEFAULT_FACTOR_FREE_ATTEMPTS)->toBe(3);
});

it('reads the empty string as unset, like every other OTS setting', function (): void {
    expect(t18Limits('', '')->passwordFreeAttempts())->toBe(LoginLimits::DEFAULT_PASSWORD_FREE_ATTEMPTS)
        ->and(t18Limits('', '')->factorFreeAttempts())->toBe(LoginLimits::DEFAULT_FACTOR_FREE_ATTEMPTS);
});

it('accepts a whole number inside the limits, as an int or as digits', function (): void {
    expect(t18Limits(3, 1)->passwordFreeAttempts())->toBe(3)
        ->and(t18Limits(3, 1)->factorFreeAttempts())->toBe(1)
        ->and(t18Limits('10', '10')->passwordFreeAttempts())->toBe(10)
        ->and(t18Limits('10', '10')->factorFreeAttempts())->toBe(10);
});

it('refuses a password allowance below its floor, naming the variable and the limits', function (): void {
    expect(static fn (): int => t18Limits(2)->passwordFreeAttempts())
        ->toThrow(RuntimeException::class, LoginLimits::PASSWORD_ENV_KEY);
});

it('refuses a password allowance above its ceiling', function (): void {
    expect(static fn (): int => t18Limits(11)->passwordFreeAttempts())
        ->toThrow(RuntimeException::class, 'between 3 and 10');
});

it('refuses a factor allowance outside its limits', function (mixed $value): void {
    expect(static fn (): int => t18Limits(null, $value)->factorFreeAttempts())
        ->toThrow(RuntimeException::class, LoginLimits::FACTOR_ENV_KEY);
})->with([
    'zero, which would refuse the first attempt' => [0],
    'eleven, one past the ceiling' => [11],
]);

it('refuses a value that is not a whole number rather than reading it as one', function (mixed $value): void {
    // Not clamped and not cast: `4.5` and `four` are typos, and reading either as
    // a number would be a limit nobody chose.
    expect(static fn (): int => t18Limits($value)->passwordFreeAttempts())
        ->toThrow(RuntimeException::class, 'whole number');
})->with([
    'a decimal' => ['4.5'],
    'a word' => ['four'],
    'a signed number' => ['-5'],
    'a float' => [4.5],
    'true, which env() casts for other settings' => [true],
]);

it('refuses either setting from one call, so a boot failure reports whichever is wrong', function (): void {
    expect(static fn () => t18Limits(5, 99)->assertUsable())
        ->toThrow(RuntimeException::class, LoginLimits::FACTOR_ENV_KEY)
        ->and(static fn () => t18Limits(99, 3)->assertUsable())
        ->toThrow(RuntimeException::class, LoginLimits::PASSWORD_ENV_KEY);
});

it('accepts both when both are inside their limits', function (): void {
    t18Limits(5, 3)->assertUsable();

    // An asserter that returns nothing proves itself by not throwing; this is
    // what makes the test fail if it ever starts returning early.
    expect(t18Limits(5, 3)->passwordFreeAttempts())->toBe(5);
});
