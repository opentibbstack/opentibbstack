<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use OpenTibbStack\Core\Identity\AttemptCounter;
use OpenTibbStack\Core\Identity\LoginGuard;
use OpenTibbStack\Core\Identity\LoginThrottled;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\SwitchTenantCache;
use Tests\Support\ClearsLoginLimits;
use Tests\Support\RequiresRedis;
use Tests\Support\RollsBackLandlordRows;

/*
 * A current practice does not change a limit key (MASTERPLAN Phase 2 deliverable
 * 14, decision 0027, task T18).
 *
 * This is the reason the counters are on the Redis **connection** rather than on
 * a cache store. `Tenancy\SwitchTenantCache` sets the prefix on the store named
 * by `cache.default` and on nothing else, which is exactly what AGENTS.md rule 8
 * asks of a cache — and exactly wrong for a counter that has to be one counter
 * wherever it is asked. A second-factor ladder that was per practice would give
 * somebody a fresh set of guesses for every practice they belong to, and the
 * handoff legs run on a practice host.
 *
 * The connection carries only `database.redis.options.prefix`, which no
 * switch-tenant task touches. What this file measures is that: the same key,
 * byte for byte, with a practice current and without one.
 *
 * Nothing here runs DDL, calls DB::purge() or asserts a literal id, which is what
 * RollsBackLandlordRows needs. No tenant database is created: making a `Tenant`
 * current is enough to move the cache prefix, which is the thing under test.
 */

uses(RollsBackLandlordRows::class, RequiresRedis::class, ClearsLoginLimits::class);

beforeEach(function (): void {
    $this->requireRedis();
    $this->clearLoginLimits();
});

it('keys a ladder the same way with a practice current and without one', function (): void {
    $counter = app(AttemptCounter::class);

    $suffix = AttemptCounter::SCOPE_FACTOR.'9001';

    $before = $counter->fullKeys($suffix);

    $tenant = new Tenant;
    $tenant->forceFill([
        'name' => 'Limit Key Practice',
        'subdomain' => 'limitkey',
        'database' => 'ots_t_limitkey_testing',
        'db_username' => 'ots_t_limitkey_testing',
        'db_password' => 'not a real password',
        'state' => 'active',
    ]);
    $tenant->save();

    $tenant->makeCurrent();

    try {
        // The cache prefix really did move, or this test would pass by measuring
        // nothing. `SwitchTenantCache` is the task that moves it.
        expect(Cache::store(config(SwitchTenantCache::STORE_CONFIG_KEY))->getStore()->getPrefix())
            ->toContain((string) $tenant->id);

        expect($counter->fullKeys($suffix))->toBe($before);
    } finally {
        $tenant->forgetCurrent();
    }
});

it('charges one ladder across a tenant switch rather than two', function (): void {
    $guard = app(LoginGuard::class);

    $suffix = AttemptCounter::SCOPE_FACTOR.'9002';

    // Three charges with nobody's practice current: the whole free allowance.
    foreach (range(1, 3) as $ignored) {
        $guard->chargeFactor(9002);
    }

    $tenant = new Tenant;
    $tenant->forceFill([
        'name' => 'Limit Charge Practice',
        'subdomain' => 'limitcharge',
        'database' => 'ots_t_limitcharge_testing',
        'db_username' => 'ots_t_limitcharge_testing',
        'db_password' => 'not a real password',
        'state' => 'active',
    ]);
    $tenant->save();

    $tenant->makeCurrent();

    try {
        // The fourth charge, made inside a practice, is the one that starts the
        // wait — so it met the three above rather than starting a ladder of its
        // own.
        $guard->chargeFactor(9002);

        expect(static fn () => $guard->chargeFactor(9002))->toThrow(LoginThrottled::class);
    } finally {
        $tenant->forgetCurrent();

        $guard->clearPasswordLadder($suffix);
    }
});
