<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use OpenTibbStack\Core\Identity\SessionDeadlines;

/*
 * The two settings that decide how long a signed-in session lives (MASTERPLAN
 * Phase 2 deliverable 13, decision 0026 section 7, task T17).
 *
 * No application, no database and no session: what a configured value means is a
 * fact about the code, in the shape `HandoffLifetimeTest` reads the handoff's
 * own lifetime.
 *
 * The thing worth pinning hardest is that these are **refused** rather than
 * clamped. `Identity\HandoffLifetime` clamps, because a token lifetime outside
 * its range costs a retry; these decide how long an unattended clinic screen
 * stays able to reach medical records, and a platform that quietly served two
 * hours where an operator wrote ten would be a platform whose security setting is
 * whatever the code felt like.
 */

function t17Deadlines(array $values = []): SessionDeadlines
{
    return new SessionDeadlines(new Repository(['ots' => $values]));
}

it('defaults to sixty minutes and twelve hours', function (): void {
    $deadlines = t17Deadlines();

    expect($deadlines->minutes())->toBe(60)
        ->and($deadlines->hours())->toBe(12)
        ->and($deadlines->idleSeconds())->toBe(3600)
        ->and($deadlines->absoluteSeconds())->toBe(43200);
});

it('reads the shipped defaults off the constants, so the two cannot drift', function (): void {
    expect(SessionDeadlines::DEFAULT_IDLE_MINUTES)->toBe(60)
        ->and(SessionDeadlines::DEFAULT_ABSOLUTE_HOURS)->toBe(12)
        ->and(SessionDeadlines::MIN_IDLE_MINUTES)->toBe(5)
        ->and(SessionDeadlines::MAX_IDLE_MINUTES)->toBe(120)
        ->and(SessionDeadlines::MIN_ABSOLUTE_HOURS)->toBe(1)
        ->and(SessionDeadlines::MAX_ABSOLUTE_HOURS)->toBe(24);
});

it('reads an unset and an empty value as the default', function (): void {
    expect(t17Deadlines(['session_idle_minutes' => null])->minutes())->toBe(60)
        ->and(t17Deadlines(['session_idle_minutes' => ''])->minutes())->toBe(60)
        ->and(t17Deadlines(['session_absolute_hours' => null])->hours())->toBe(12)
        ->and(t17Deadlines(['session_absolute_hours' => ''])->hours())->toBe(12);
});

it('takes a value an operator wrote, as a string or as a number', function (): void {
    expect(t17Deadlines(['session_idle_minutes' => '15'])->minutes())->toBe(15)
        ->and(t17Deadlines(['session_idle_minutes' => 15])->idleSeconds())->toBe(900)
        ->and(t17Deadlines(['session_absolute_hours' => '8'])->hours())->toBe(8)
        ->and(t17Deadlines(['session_absolute_hours' => 8])->absoluteSeconds())->toBe(28800);
});

it('accepts each limit exactly', function (): void {
    expect(t17Deadlines(['session_idle_minutes' => 5])->minutes())->toBe(5)
        ->and(t17Deadlines(['session_idle_minutes' => 120])->minutes())->toBe(120)
        ->and(t17Deadlines(['session_absolute_hours' => 1])->hours())->toBe(1)
        ->and(t17Deadlines(['session_absolute_hours' => 24])->hours())->toBe(24);
});

it('refuses an idle time under the limit, and names the variable and the limits', function (): void {
    expect(static fn (): int => t17Deadlines(['session_idle_minutes' => 4])->minutes())
        ->toThrow(RuntimeException::class, 'OTS_SESSION_IDLE_MINUTES');

    try {
        t17Deadlines(['session_idle_minutes' => 4])->minutes();
    } catch (RuntimeException $refusal) {
        expect($refusal->getMessage())->toContain('[4] minutes')
            ->and($refusal->getMessage())->toContain('between 5 and 120')
            ->and($refusal->getMessage())->toContain('ots.session_idle_minutes');
    }
});

it('refuses an idle time over the limit rather than clamping it', function (): void {
    // The clamping test, written as its opposite: 600 does not become 120.
    expect(static fn (): int => t17Deadlines(['session_idle_minutes' => 600])->minutes())
        ->toThrow(RuntimeException::class, 'OTS_SESSION_IDLE_MINUTES');
});

it('refuses an absolute time outside the limits rather than clamping it', function (): void {
    expect(static fn (): int => t17Deadlines(['session_absolute_hours' => 0])->hours())
        ->toThrow(RuntimeException::class, 'OTS_SESSION_ABSOLUTE_HOURS')
        ->and(static fn (): int => t17Deadlines(['session_absolute_hours' => 25])->hours())
        ->toThrow(RuntimeException::class, 'OTS_SESSION_ABSOLUTE_HOURS');
});

it('refuses a value that is not a whole number', function (): void {
    foreach (['90 minutes', '1.5', '-5', 'an hour', true, 1.5, []] as $value) {
        expect(static fn (): int => t17Deadlines(['session_idle_minutes' => $value])->minutes())
            ->toThrow(RuntimeException::class, 'whole number of minutes');
    }

    expect(static fn (): int => t17Deadlines(['session_absolute_hours' => '12.0'])->hours())
        ->toThrow(RuntimeException::class, 'whole number of hours');
});

it('names the configuration keys the settings file writes', function (): void {
    // The probe for every test above: they pass values under these keys, so a
    // renamed key would make all of them pass by reading nothing.
    expect(SessionDeadlines::IDLE_CONFIG_KEY)->toBe('ots.session_idle_minutes')
        ->and(SessionDeadlines::ABSOLUTE_CONFIG_KEY)->toBe('ots.session_absolute_hours')
        ->and(SessionDeadlines::IDLE_ENV_KEY)->toBe('OTS_SESSION_IDLE_MINUTES')
        ->and(SessionDeadlines::ABSOLUTE_ENV_KEY)->toBe('OTS_SESSION_ABSOLUTE_HOURS');
});
