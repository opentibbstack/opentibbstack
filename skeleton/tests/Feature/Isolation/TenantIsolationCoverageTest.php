<?php

declare(strict_types=1);

use OpenTibbStack\Core\Tenancy\SwitchTenantCache;
use OpenTibbStack\Core\Tenancy\SwitchTenantDatabase;
use OpenTibbStack\Core\Tenancy\SwitchTenantQueue;
use OpenTibbStack\Core\Tenancy\SwitchTenantSession;
use Tests\Isolation\IsolationRegistry;
use Tests\Isolation\IsolationSurface;

/*
 * Every tenant-scoped surface is either proved or witnessed as unwired (Phase 1
 * deliverable 9, task T7).
 *
 * This is the half of the harness that refuses a vacuous pass. Two of the
 * surfaces in MASTERPLAN Phase 1 deliverable 5 do not follow a tenant yet — the
 * queue in task T9 and file storage in Phase 7 — and two more arrive with
 * Phase 3, so an honest harness has to say so — and prove
 * that it is saying something true, not writing a comment. Each pending surface
 * carries a witness that must hold while it is unwired, asserting the concrete
 * absent thing: no switch-tenant task for that surface, and the configured
 * store still the shared one. The day a surface is wired, its witness goes
 * false, this file fails, and the message names the surface and says to register
 * an isolation case (AGENTS.md rule 27: a check is replaced by a stronger one,
 * never dropped).
 *
 * On top of the witnesses, the registered switch-tenant tasks are **pinned**:
 * `multitenancy.switch_tenant_tasks` must be exactly the list
 * `Tests\Isolation\IsolationRegistry::switchTenantTaskSurfaces()` maps to
 * surfaces. A witness matches on a task's class name, which is what lets a
 * failure name the surface; the pin does not care about the name, so a task
 * called anything at all still has to be accounted for.
 *
 * Nothing here is skipped and nothing is marked todo.
 */

it('accounts for every surface exactly once, as proved or as pending', function (IsolationSurface $surface): void {
    $proved = array_map(
        static fn (object $case): IsolationSurface => $case->surface(),
        IsolationRegistry::cases(),
    );

    $pending = array_map(
        static fn (object $entry): IsolationSurface => $entry->surface,
        IsolationRegistry::pending(),
    );

    $isProved = in_array($surface, $proved, true);
    $isPending = in_array($surface, $pending, true);

    if (! $isProved && ! $isPending) {
        $this->fail(sprintf(
            'Surface [%s] (%s) is in Tests\Isolation\IsolationSurface but is neither proved by a case in '
            .'IsolationRegistry::cases() nor declared unwired in IsolationRegistry::pending(). A tenant-scoped '
            .'resource needs a switching task and an isolation test (decision 0003), or an explicit witnessed '
            .'statement that it has neither.',
            $surface->value,
            $surface->label(),
        ));
    }

    if ($isProved && $isPending) {
        $this->fail(sprintf(
            'Surface [%s] is both proved and pending. A surface that has an isolation case must have its pending '
            .'entry removed, or the suite reports it as unwired while testing it.',
            $surface->value,
        ));
    }

    expect($isProved !== $isPending)->toBeTrue();
})->with(IsolationSurface::cases());

it('still measures every pending surface as unwired', function (): void {
    $wired = [];

    foreach (IsolationRegistry::pending() as $entry) {
        if (! $entry->stillUnwired()) {
            $wired[] = $entry->nowWiredMessage();
        }
    }

    if ($wired !== []) {
        $this->fail("A surface declared unwired is now wired:\n - ".implode("\n - ", $wired));
    }

    expect($wired)->toBe([]);
});

it('gives every pending surface a reason, a landing task and a witness in words', function (): void {
    // Not skipped when the list is empty: an empty list means every surface is
    // proved, which is a pass, and a skipped test would report that the same way
    // it reports a test nobody ran (AGENTS.md rule 27).
    expect(IsolationRegistry::pending())->toBeArray();

    foreach (IsolationRegistry::pending() as $entry) {
        expect($entry->reason)->not->toBe('')
            ->and($entry->landsIn)->not->toBe('')
            // The witness in words is what a reviewer reads to decide whether
            // the closure can ever go false. A pending entry without it would
            // be a witness nobody can audit.
            ->and($entry->witnessExpression)->not->toBe('')
            ->and($entry->witnessExpression)->toContain('switch_tenant_tasks');
    }
});

it('declares each surface pending at most once', function (): void {
    $surfaces = array_map(
        static fn (object $entry): string => $entry->surface->value,
        IsolationRegistry::pending(),
    );

    expect($surfaces)->toBe(array_values(array_unique($surfaces)));
});

it('registers exactly the switch-tenant tasks the registry accounts for', function (): void {
    // The pin. The witnesses below match on a task's class name, which is what
    // lets a failure say "the cache is now tenant-aware"; but a task named
    // nothing in particular — MoveStuff, TenantBootTask — would slip past every
    // one of them. This check does not care what a task is called: the
    // registered list must be exactly the list the registry maps to surfaces.
    $tasks = config('multitenancy.switch_tenant_tasks');

    expect($tasks)->toBeArray();

    $unmapped = IsolationRegistry::unmappedSwitchTasks($tasks);
    $missing = IsolationRegistry::missingSwitchTasks($tasks);

    if ($unmapped !== []) {
        $this->fail(sprintf(
            'These switch-tenant tasks are registered in config/multitenancy.php but unknown to the isolation '
            ."harness:\n - %s\n\nA task that makes a resource follow the tenant is a tenant-scoped resource that "
            .'needs an isolation test (decision 0003). Register an IsolationCase for it in '
            .'Tests\Isolation\IsolationRegistry::cases(), map the task to its surface in '
            .'IsolationRegistry::switchTenantTaskSurfaces(), and remove that surface\'s pending entry.',
            implode("\n - ", $unmapped),
        ));
    }

    if ($missing !== []) {
        $this->fail(sprintf(
            "The isolation harness expects these switch-tenant tasks, and they are not registered:\n - %s\n\n"
            .'Either the task was removed, in which case its surface is no longer wired and goes back to '
            .'IsolationRegistry::pending(), or the mapping in '
            .'IsolationRegistry::switchTenantTaskSurfaces() is wrong.',
            implode("\n - ", $missing),
        ));
    }

    expect($unmapped)->toBe([])
        ->and($missing)->toBe([])
        // Today: four tasks, the database connection (task T5b), the cache and
        // the session (task T8), and the queue (task T9). File storage is the
        // fifth and lands in Phase 7.
        ->and(array_keys(IsolationRegistry::switchTenantTaskSurfaces()))
        ->toBe([
            SwitchTenantDatabase::class,
            SwitchTenantCache::class,
            SwitchTenantSession::class,
            SwitchTenantQueue::class,
        ]);
});

it('fails the pin when an unknown switch-tenant task is registered', function (): void {
    // Proves the comparison bites against a list handed to it, rather than
    // waiting for the next task to be registered for real. Deliberately a name
    // none of the witnesses match, so the only thing that can catch it is the
    // pin.
    $registered = [
        SwitchTenantDatabase::class,
        SwitchTenantCache::class,
        SwitchTenantSession::class,
        SwitchTenantQueue::class,
    ];
    $withExtra = [...$registered, 'App\\Tenancy\\MoveStuff'];

    expect(IsolationRegistry::unmappedSwitchTasks($withExtra))->toBe(['App\\Tenancy\\MoveStuff'])
        ->and(IsolationRegistry::missingSwitchTasks($withExtra))->toBe([])
        // And the other direction: a task the registry expects, gone.
        ->and(IsolationRegistry::missingSwitchTasks([]))->toBe($registered)
        ->and(IsolationRegistry::unmappedSwitchTasks([]))->toBe([])
        // A non-string entry — a closure, an object — is not quietly ignored.
        ->and(IsolationRegistry::unmappedSwitchTasks([new stdClass]))->toBe(['stdClass']);
});

it('maps every registered switch-tenant task to a surface that is proved, not pending', function (): void {
    $pending = array_map(
        static fn (object $entry): IsolationSurface => $entry->surface,
        IsolationRegistry::pending(),
    );

    foreach (IsolationRegistry::switchTenantTaskSurfaces() as $task => $surface) {
        if (in_array($surface, $pending, true)) {
            $this->fail(sprintf(
                'Task [%s] is registered for surface [%s], which is also declared unwired. Registering the task is '
                .'what wires the surface: remove the pending entry and add an isolation case.',
                $task,
                $surface->value,
            ));
        }
    }

    expect($pending)->not->toContain(IsolationSurface::Database);
});

it('proves at least one surface for real, so the harness itself is not vacuous', function (): void {
    // If every surface were pending, this file would pass while the matrix
    // proved nothing at all. The database surface is wired since task T5b and
    // is proved in TenantIsolationMatrixTest.php.
    expect(IsolationRegistry::cases())->not->toBe([])
        ->and(array_map(
            static fn (object $case): string => $case->surface()->value,
            IsolationRegistry::cases(),
        ))->toContain(IsolationSurface::Database->value);
});
