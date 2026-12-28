<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use OpenTibbStack\Core\Console\MigrationLock;
use OpenTibbStack\Core\Contracts\VerifiesCredentials;
use OpenTibbStack\Core\Encryption\AddressPseudonym;
use OpenTibbStack\Core\Identity\AttemptCounter;
use OpenTibbStack\Core\Identity\LoginGuard;
use OpenTibbStack\Core\Identity\LoginLimitUnavailable;
use OpenTibbStack\Core\Identity\VerifyCredentials;
use OpenTibbStack\Core\Tenancy\RedisRequirements;
use Tests\Support\ClearsLoginLimits;
use Tests\Support\RequiresRedis;
use Tests\Support\RollsBackLandlordRows;
use Tests\Support\StampsSessions;
use Tests\Support\TotpFixtures;

/*
 * An attempt that cannot be counted is an attempt that is not made (MASTERPLAN
 * Phase 2 deliverable 14, decision 0027, task T18).
 *
 * Login protection fails **closed**. Failing open was considered and refused: a
 * platform that stopped counting when its cache went away would turn one
 * restarted Redis, or one `CONFIG SET`, into an unlimited guessing surface
 * against every account at once. `config/cache.php` already states the house rule
 * in the note that removed Laravel's `failover` store — "A cache that cannot be
 * reached is a platform that is down … and it fails closed (AGENTS.md rule 8)".
 *
 * Two causes reach the same 503, and neither says why: a Redis that cannot be
 * reached, and a derivation key that is missing or malformed. The second is
 * unreachable outside `local` and `testing`, because the boot refuses there; in
 * those two the sign-in screen answers 503 and the **log** names the setting,
 * never its value (AGENTS.md rule 12).
 *
 * Nothing here runs DDL, calls DB::purge() or asserts a literal id, which is what
 * RollsBackLandlordRows needs.
 */

uses(
    RollsBackLandlordRows::class,
    StampsSessions::class,
    TotpFixtures::class,
    RequiresRedis::class,
    ClearsLoginLimits::class,
);

beforeEach(function (): void {
    $this->requireRedis();
    $this->clearLoginLimits();
});

/**
 * Make the counters' Redis connection unreachable, for this test only.
 *
 * The factory is replaced rather than the configuration, and that is measured
 * rather than preferred: `Illuminate\Redis\RedisManager` captures
 * `config('database.redis')` in its constructor, so changing a port afterwards
 * changes nothing and a test that did it would pass by proving that the sign-in
 * still worked. Replacing the factory is what a dead server looks like to the one
 * class that dials it.
 *
 * The services that were handed the old factory are forgotten, in dependency
 * order, which is `CountsHashOperations`' technique.
 */
function t18BreakTheCounters(): void
{
    $real = app('redis');

    app()->instance('redis', new class($real) implements RedisFactory
    {
        public function __construct(private readonly RedisFactory $inner) {}

        public function connection($name = null)
        {
            // Only the connection the counters dial. The session and the cache are
            // on `cache` and keep working, which is the case worth proving: a
            // platform whose session store is fine and whose limiter is not must
            // still refuse to guess.
            if ($name === MigrationLock::CONNECTION) {
                throw new RuntimeException('No connection could be made.');
            }

            return $this->inner->connection($name);
        }
    });

    foreach ([
        AttemptCounter::class,
        LoginGuard::class,
        VerifyCredentials::class,
        VerifiesCredentials::class,
    ] as $singleton) {
        app()->forgetInstance($singleton);
    }
}

it('answers 503 and signs nobody in when the counters cannot be reached', function (): void {
    $this->totpIdentity('outage');

    // The session and the cache are on the `cache` connection and keep working, so
    // this is an outage of the counters alone — which is the case worth proving: a
    // platform whose session store is fine and whose limiter is not must still
    // refuse to guess.
    t18BreakTheCounters();

    $this->post('http://ots.test/sign-in', [
        'email' => 'outage@example.invalid',
        'password' => 'correct horse battery',
    ])
        ->assertStatus(503)
        // Never the refusal sentence, which says the details were wrong: that
        // would be a lie, and it would send somebody to retype a password that
        // was correct.
        ->assertSee(LoginLimitUnavailable::MESSAGE, false);

    expect(session()->has('ots.pending_identity'))->toBeFalse();
});

it('names no Redis host, port or address in what the person is shown', function (): void {
    $this->totpIdentity('quiet');

    t18BreakTheCounters();

    $response = $this->post('http://ots.test/sign-in', [
        'email' => 'quiet@example.invalid',
        'password' => 'correct horse battery',
    ])->assertStatus(503);

    expect($response->getContent())->not->toContain('6379')
        ->and($response->getContent())->not->toContain('127.0.0.1')
        ->and($response->getContent())->not->toContain('quiet@example.invalid')
        ->and($response->getContent())->not->toContain('Redis');
});

it('refuses to derive a handle without a usable key, naming the setting and not the value', function (): void {
    $pseudonyms = new AddressPseudonym(new Repository([
        'ots' => ['pseudonym_key' => null],
    ]));

    expect(static fn (): string => $pseudonyms->for('somebody@example.invalid'))
        ->toThrow(LoginLimitUnavailable::class);

    // What an operator is told is the name of the setting. The value is never in
    // it, which is the whole of AGENTS.md rule 12 for this key.
    expect(LoginLimitUnavailable::KEY_REPORT)
        ->toContain(AddressPseudonym::ENV_KEY)
        ->and(LoginLimitUnavailable::KEY_REPORT)->toContain(AddressPseudonym::CONFIG_KEY);
});

it('refuses a key that is the wrong length or not hexadecimal', function (mixed $key): void {
    $pseudonyms = new AddressPseudonym(new Repository([
        'ots' => ['pseudonym_key' => $key],
    ]));

    expect(static fn (): string => $pseudonyms->for('somebody@example.invalid'))
        ->toThrow(LoginLimitUnavailable::class);
})->with([
    'too short' => ['abcd'],
    'one character short' => [str_repeat('a', 63)],
    'one character long' => [str_repeat('a', 65)],
    'not hexadecimal' => [str_repeat('z', 64)],
    'not a string' => [12345],
]);

it('refuses to boot on a missing key outside the relaxed environments', function (): void {
    $config = new Repository(['ots' => ['pseudonym_key' => null]]);

    expect(static fn () => AddressPseudonym::assertConfigured(
        'production',
        $config,
        RedisRequirements::RELAXED_ENVIRONMENTS,
    ))->toThrow(RuntimeException::class, AddressPseudonym::ENV_KEY);
});

it('does not refuse to boot in local or testing', function (string $environment): void {
    $config = new Repository(['ots' => ['pseudonym_key' => null]]);

    AddressPseudonym::assertConfigured($environment, $config, RedisRequirements::RELAXED_ENVIRONMENTS);

    // An asserter that returns nothing proves itself by not throwing; this is
    // what makes the test fail if the exemption is ever dropped silently.
    expect(RedisRequirements::RELAXED_ENVIRONMENTS)->toContain($environment);
})->with([
    'local' => ['local'],
    'testing' => ['testing'],
]);

it('accepts the key the suite runs on', function (): void {
    AddressPseudonym::assertConfigured('production', app('config'), RedisRequirements::RELAXED_ENVIRONMENTS);

    expect(app(AddressPseudonym::class)->for('somebody@example.invalid'))
        ->toMatch('/\A[0-9a-f]{32}\z/');
});

it('keeps every ceiling and every ladder on keys an operator can name', function (): void {
    // The literal key an operator passes to `DEL`, in one place, which is
    // `MigrationLock::fullKey()`'s shape and its reason.
    $keys = app(AttemptCounter::class)->fullKeys(AttemptCounter::SCOPE_FACTOR.'7');

    expect($keys['count'])->toEndWith(AttemptCounter::KEY_PREFIX.'2f:7:n')
        ->and($keys['wait'])->toEndWith(AttemptCounter::KEY_PREFIX.'2f:7:w')
        ->and($keys['count'])->toStartWith((string) config('database.redis.options.prefix'));
});
