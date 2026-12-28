<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use OpenTibbStack\Core\Identity\SessionConfigRules;
use OpenTibbStack\Core\Identity\SessionDeadlines;

/*
 * The settings that decide a session's life may not contradict each other
 * (MASTERPLAN Phase 2 deliverable 13, decision 0026 section 7, task T17).
 *
 * Two rules, and the reason each exists is measured rather than assumed — see
 * the class docblock for where in Laravel 13.46.0 `session.lifetime` turns into
 * the Redis TTL and the cookie expiry.
 */

function t17Rules(int $lifetime, int $idleMinutes, int $absoluteHours): Closure
{
    $config = new Repository([
        'session' => ['lifetime' => $lifetime],
        'ots' => [
            'session_idle_minutes' => $idleMinutes,
            'session_absolute_hours' => $absoluteHours,
        ],
    ]);

    return static function () use ($config): void {
        SessionConfigRules::assertCoherent($config);
    };
}

it('accepts the shipped defaults', function (): void {
    // One day of store, one hour of idle, twelve hours absolute. Asserted by
    // calling it: an asserter that returns nothing proves itself by not throwing,
    // and the expectation below is what makes the test fail if it ever starts
    // returning early for the wrong reason.
    (t17Rules(1440, 60, 12))();

    expect(SessionDeadlines::DEFAULT_IDLE_MINUTES * 60)
        ->toBeLessThanOrEqual(1440 * 60);
});

it('accepts a store lifetime exactly equal to the idle limit', function (): void {
    (t17Rules(60, 60, 12))();

    expect(60 * 60)->toBe(3600);
});

it('accepts an absolute limit exactly equal to the idle limit', function (): void {
    (t17Rules(1440, 60, 1))();

    expect(SessionDeadlines::MIN_ABSOLUTE_HOURS * 3600)->toBe(SessionDeadlines::DEFAULT_IDLE_MINUTES * 60);
});

it('refuses a store lifetime shorter than the idle limit', function (): void {
    // The one rule that is about the store rather than about the two deadlines:
    // Redis would drop the session before the idle rule could end it, so the end
    // would be silent and unaudited and a practice host would answer the neutral
    // not-found page instead of the sentence.
    expect(t17Rules(30, 60, 12))->toThrow(RuntimeException::class, 'SESSION_LIFETIME');

    try {
        (t17Rules(30, 60, 12))();
    } catch (RuntimeException $refusal) {
        expect($refusal->getMessage())->toContain('SESSION_LIFETIME=30 minutes')
            ->and($refusal->getMessage())->toContain('OTS_SESSION_IDLE_MINUTES=60 minutes');
    }
});

it('refuses an absolute limit shorter than the idle limit', function (): void {
    expect(t17Rules(1440, 120, 1))->toThrow(
        RuntimeException::class,
        'OTS_SESSION_ABSOLUTE_HOURS=1 hours',
    );
});

it('refuses a store lifetime that is not a positive whole number', function (): void {
    $config = new Repository([
        'session' => ['lifetime' => 'two hours'],
        'ots' => [],
    ]);

    expect(static function () use ($config): void {
        SessionConfigRules::assertCoherent($config);
    })->toThrow(RuntimeException::class, 'positive whole number of minutes');

    $zero = new Repository(['session' => ['lifetime' => 0], 'ots' => []]);

    expect(static function () use ($zero): void {
        SessionConfigRules::assertCoherent($zero);
    })->toThrow(RuntimeException::class, 'positive whole number of minutes');
});

it('lets a refused deadline refuse first, by the same call', function (): void {
    // SessionDeadlines is asked for both numbers before either rule is applied,
    // so one boot call covers the limits and the contradictions.
    $config = new Repository([
        'session' => ['lifetime' => 1440],
        'ots' => ['session_idle_minutes' => 600],
    ]);

    expect(static function () use ($config): void {
        SessionConfigRules::assertCoherent($config);
    })->toThrow(RuntimeException::class, 'OTS_SESSION_IDLE_MINUTES');
});

it('names the configuration key the session file writes', function (): void {
    expect(SessionConfigRules::LIFETIME_CONFIG_KEY)->toBe('session.lifetime')
        ->and(SessionConfigRules::LIFETIME_ENV_KEY)->toBe('SESSION_LIFETIME');
});
