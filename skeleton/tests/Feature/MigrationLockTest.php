<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Redis;
use OpenTibbStack\Core\Console\MigrationLock;
use OpenTibbStack\Core\Models\Landlord\Tenant;
use OpenTibbStack\Core\Tenancy\SwitchTenantCache;
use Tests\Support\ClearsMigrationLocks;
use Tests\Support\RefreshesLandlordDatabase;
use Tests\Support\RequiresRedis;

/*
 * The mandatory platform-wide migration lock (Phase 1 task T8).
 *
 * MASTERPLAN carried this forward in these words: "The platform-wide tenant
 * migration lock is opt-in and per host (file cache driver), so two app servers
 * or a forgotten flag can migrate one tenant database twice: at T8 make the lock
 * mandatory and use Redis."
 *
 * ## How "two app servers cannot both migrate" is proved with one server
 *
 * It is not proved by starting a second machine. It is proved as three
 * properties, each measurable in one process, which together are what "per host"
 * failed on:
 *
 *  1. **the lock is in Redis, on a store of its own.** A file lock is a path on
 *     one host's disk; a Redis key is one key for every host pointing at that
 *     Redis. Asserted by reading the key off the server by its literal name.
 *  2. **the key is the same string everywhere.** It holds no hostname, no pid
 *     and no environment, and it does not move when a tenant becomes current,
 *     which is the one thing in OTS that changes a cache prefix.
 *  3. **a lock held by a foreign owner refuses this process**, and this process
 *     cannot release it. A foreign owner token is exactly what a second app
 *     server leaves in that key.
 *
 * What is not proved here is a real two-machine race, and this file does not
 * imply otherwise.
 *
 * No tenant is created anywhere in this file: `ots:migrate-tenants` locks before
 * it selects, so an empty `tenants` table exercises every lock path. The file
 * therefore adds no database to the test server.
 */

uses(RefreshesLandlordDatabase::class, ClearsMigrationLocks::class, RequiresRedis::class);

beforeEach(function (): void {
    $this->requireRedis();

    // RefreshesLandlordDatabase has already cleared both keys and run
    // ots:migrate-landlord, which took and released the landlord lock. Cleared
    // again so each test starts from no lock at all.
    $this->clearMigrationLocks();
});

afterEach(function (): void {
    $this->clearMigrationLocks();
});

/**
 * Whether a lock key exists on the server, read by name on the lock's own
 * connection.
 */
function lockExists(string $name): bool
{
    return Redis::connection(MigrationLock::CONNECTION)->command('exists', [$name]) === 1;
}

/**
 * The owner token currently written into a lock key, or null.
 */
function lockOwner(string $name): ?string
{
    $owner = Redis::connection(MigrationLock::CONNECTION)->command('get', [$name]);

    return is_string($owner) ? $owner : null;
}

it('runs with no flag and leaves no lock behind', function (): void {
    expect(lockExists(MigrationLock::KEY_TENANTS))->toBeFalse();

    $exitCode = Artisan::call('ots:migrate-tenants', ['--force' => true]);

    expect($exitCode)->toBe(0)
        // Released in a finally, so a run that changed nothing still hands the
        // lock back rather than leaving every other app server refused for the
        // whole TTL.
        ->and(lockExists(MigrationLock::KEY_TENANTS))->toBeFalse();
});

it('refuses ots:migrate-tenants while another run holds the lock, and exits 1', function (): void {
    $locks = app(MigrationLock::class);

    // The owner token a second app server would have left here.
    $foreign = 'web-02:41821:'.bin2hex(random_bytes(8));

    expect($locks->take(MigrationLock::KEY_TENANTS, $foreign))->not->toBeNull();

    $exitCode = Artisan::call('ots:migrate-tenants', ['--force' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('Another run holds the migration lock')
        ->and($output)->toContain('web-02:41821')
        ->and($output)->toContain($locks->fullKey(MigrationLock::KEY_TENANTS))
        // The refused run did not steal it, and did not release it on its way
        // out.
        ->and(lockOwner(MigrationLock::KEY_TENANTS))->toBe($foreign);
});

it('refuses ots:migrate-landlord while another run holds its lock, and exits 1', function (): void {
    $locks = app(MigrationLock::class);

    $foreign = 'web-02:41822:'.bin2hex(random_bytes(8));

    expect($locks->take(MigrationLock::KEY_LANDLORD, $foreign))->not->toBeNull();

    $exitCode = Artisan::call('ots:migrate-landlord', ['--force' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('Another run holds the migration lock')
        ->and(lockOwner(MigrationLock::KEY_LANDLORD))->toBe($foreign);
});

it('gives the two commands two different keys, so neither blocks the other', function (): void {
    $locks = app(MigrationLock::class);

    expect($locks->take(MigrationLock::KEY_TENANTS, 'web-02:1:aa'))->not->toBeNull();

    // The landlord run is not blocked by a tenant run: different databases,
    // different keys.
    expect(Artisan::call('ots:migrate-landlord', ['--force' => true]))->toBe(0)
        ->and(MigrationLock::KEY_TENANTS)->not->toBe(MigrationLock::KEY_LANDLORD);
});

it('writes the literal key the README tells an operator to delete', function (): void {
    $locks = app(MigrationLock::class);

    expect($locks->take(MigrationLock::KEY_TENANTS, 'web-02:2:bb'))->not->toBeNull();

    // Read as whole key names off the server, so this is the literal string in
    // Redis including the client prefix, not a string this test composed. The
    // pattern is the suite's own prefix, so nothing outside the test keyspace is
    // listed.
    $keys = Redis::connection(MigrationLock::CONNECTION)->command('keys', ['*']);

    expect($keys)->toBeArray()
        ->and($keys)->toContain($locks->fullKey(MigrationLock::KEY_TENANTS))
        ->and($locks->fullKey(MigrationLock::KEY_TENANTS))
        ->toBe((string) config('database.redis.options.prefix').MigrationLock::KEY_TENANTS);
});

it('keys the lock the same whether or not a tenant is current', function (): void {
    $locks = app(MigrationLock::class);
    $task = app(SwitchTenantCache::class);

    $before = $locks->fullKey(MigrationLock::KEY_TENANTS);

    $tenant = new Tenant;
    $tenant->id = 7;

    // The one thing in OTS that moves a cache prefix. If the lock lived on the
    // default store, this is where its key would change — and a run on an app
    // server with no tenant current would not see a run on one that had.
    $task->makeCurrent($tenant);

    expect($locks->take(MigrationLock::KEY_TENANTS, 'web-02:3:cc'))->not->toBeNull();

    $keys = Redis::connection(MigrationLock::CONNECTION)->command('keys', ['*']);

    expect($locks->fullKey(MigrationLock::KEY_TENANTS))->toBe($before)
        ->and($keys)->toContain($before);

    $task->forgetCurrent();

    expect($locks->fullKey(MigrationLock::KEY_TENANTS))->toBe($before);
});

it('carries no host, pid or environment in the key', function (): void {
    $host = gethostname();

    foreach ([MigrationLock::KEY_TENANTS, MigrationLock::KEY_LANDLORD] as $key) {
        expect($key)->not->toContain((string) getmypid())
            ->and($key)->not->toContain('testing');

        if (is_string($host) && $host !== '') {
            expect($key)->not->toContain($host);
        }
    }
});

it('names the host and pid in the owner token, and makes each one unique', function (): void {
    $locks = app(MigrationLock::class);

    $first = $locks->newOwner();
    $second = $locks->newOwner();

    expect($first)->not->toBe($second)
        ->and($first)->toContain((string) getmypid())
        ->and(substr_count($first, ':'))->toBe(2);
});

it('refreshes the lock while it is ours and refuses once it is not', function (): void {
    $locks = app(MigrationLock::class);

    $lock = $locks->take(MigrationLock::KEY_TENANTS);

    expect($lock)->not->toBeNull();

    // This is the call ots:migrate-tenants makes before every tenant. True
    // means "still ours, and good for another full TTL".
    expect($lock->refresh())->toBeTrue()
        ->and(Redis::connection(MigrationLock::CONNECTION)->command('ttl', [MigrationLock::KEY_TENANTS]))
        ->toBeGreaterThan(0);

    // The lock expiring is what this stands for: the key goes, another run takes
    // it, and ours must not believe it still holds anything. Deleted by name —
    // our own key, and the only two keys this suite ever deletes.
    $this->clearMigrationLocks();

    expect($lock->refresh())->toBeFalse();

    // And once another owner has it, refreshing still fails, which is what stops
    // a run that lost the lock from carrying on over a tenant the new holder is
    // migrating.
    expect($locks->take(MigrationLock::KEY_TENANTS, 'web-02:4:dd'))->not->toBeNull()
        ->and($lock->refresh())->toBeFalse();
});

it('cannot release a lock another run owns', function (): void {
    $locks = app(MigrationLock::class);

    $foreign = 'web-02:5:ee';

    expect($locks->take(MigrationLock::KEY_TENANTS, $foreign))->not->toBeNull();

    // A second holder for the same key, with our own owner token: acquisition
    // fails, so there is nothing to release, and the key is untouched.
    expect($locks->take(MigrationLock::KEY_TENANTS))->toBeNull()
        ->and(lockOwner(MigrationLock::KEY_TENANTS))->toBe($foreign);
});

it('defaults the TTL to fifteen minutes and clamps what is configured', function (): void {
    $locks = app(MigrationLock::class);

    expect($locks->ttl())->toBe(MigrationLock::DEFAULT_TTL);

    config([MigrationLock::TTL_CONFIG_KEY => 1]);
    expect(app(MigrationLock::class)->ttl())->toBe(MigrationLock::MIN_TTL);

    config([MigrationLock::TTL_CONFIG_KEY => 86_400]);
    expect(app(MigrationLock::class)->ttl())->toBe(MigrationLock::MAX_TTL);

    // A string, which is what an environment variable always is.
    config([MigrationLock::TTL_CONFIG_KEY => '1200']);
    expect(app(MigrationLock::class)->ttl())->toBe(1200);

    config([MigrationLock::TTL_CONFIG_KEY => 'soon']);
    expect(static fn (): int => app(MigrationLock::class)->ttl())
        ->toThrow(RuntimeException::class, MigrationLock::TTL_ENV_KEY);
});

it('gives the lock the configured TTL on the server', function (): void {
    config([MigrationLock::TTL_CONFIG_KEY => 120]);

    expect(app(MigrationLock::class)->take(MigrationLock::KEY_TENANTS))->not->toBeNull();

    $ttl = Redis::connection(MigrationLock::CONNECTION)->command('ttl', [MigrationLock::KEY_TENANTS]);

    // A TTL at all is the point: a crashed run unblocks the platform by itself,
    // with no operator deleting anything.
    expect($ttl)->toBeGreaterThan(0)
        ->and($ttl)->toBeLessThanOrEqual(120);
});

it('reports the Redis version the suite ran against', function (): void {
    // Recorded, never pinned: OTS needs nothing newer than Redis 5.0, so a test
    // that asserted a version would fail on a platform that is fully supported.
    expect($this->redisVersion())->toMatch('/\A[0-9]+\.[0-9]+\./');
});
