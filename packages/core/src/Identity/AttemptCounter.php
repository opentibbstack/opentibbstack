<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Log;
use OpenTibbStack\Core\Console\MigrationLock;
use OpenTibbStack\Core\Tenancy\SwitchTenantCache;
use Throwable;

/**
 * The counters behind every wait and every ceiling (Phase 2 deliverable 14,
 * decision 0027, task T18).
 *
 * The one class in OTS that may spell a key under {@see KEY_PREFIX}, pinned to
 * this file by `skeleton/tests/Architecture/LimitKeyBoundaryTest.php` in the
 * shape `GuardCallBoundaryTest` already pins the session keys: a key assembled
 * somewhere else is a key assembled without the rules below.
 *
 * ## One EVAL, because check-then-count is not a limit
 *
 * Every charge is a **single** Lua script: it refuses while a wait is in force
 * and otherwise counts the attempt, starts the wait that attempt causes, and
 * allows it — in one atomic step. Two things follow, and both are the point:
 *
 *  - any number of parallel requests may arrive before any of them finishes, and
 *    exactly as many are allowed as there are charges left. A check followed by a
 *    separate count lets all of them read a count below the limit first, which is
 *    the extra guess this class exists to refuse.
 *  - a request refused during a wait is not counted, so hammering the endpoint
 *    cannot push the ladder higher while somebody waits.
 *
 * Laravel's own tools are not used and this is measured rather than assumed.
 * `Illuminate\Cache\RateLimiter::hit()` is `add()`, `add()` and `increment()` —
 * three round trips with the race above between the first and the last.
 * `Illuminate\Cache\RedisStore::increment()` is `INCRBY` with no expiry, so a key
 * it creates never expires and a ladder would never reset.
 *
 * ## Why the Redis connection and not a cache store
 *
 * Two reasons, and the first is decisive: a raw `EVAL` goes to a **connection**,
 * and a cache store would be a store nothing on this path ever reads. The second
 * is the one `config/cache.php` gives for {@see MigrationLock}'s dedicated store —
 * {@see SwitchTenantCache} moves the *default* cache store's prefix with the
 * current tenant, so a counter kept there would be a different counter on a
 * practice host, and the second-factor counter has to be one counter wherever it
 * is asked. The connection carries only `database.redis.options.prefix`, which no
 * tenant switch touches; `tests/Feature/Identity/LoginLimitTenantKeyTest.php`
 * proves the key is the same with a tenant current and without one.
 *
 * The connection is {@see MigrationLock::CONNECTION}, `default`, which is also the
 * connection that class reads its lock back on.
 *
 * ## What is in a key and what is never in one
 *
 * No email address, readable or digested, reaches a key. The password ladder is
 * keyed by `Encryption\AddressPseudonym`, which is a keyed derivation nobody can
 * reverse or enumerate; the second-factor ladders and every ceiling are keyed by
 * an identity id, which is a record id and the handle decision 0016 says to use;
 * a known browser's ladder is keyed by its **row id** and never by the handle in
 * the cookie, because that handle is a secret while its rows are live.
 *
 * ## Failing closed
 *
 * Any Redis failure is {@see LoginLimitUnavailable}, which is a 503 and never a
 * refusal sentence. See that class for why failing open was refused.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class AttemptCounter
{
    /**
     * Every key this class writes begins with this, and no other file spells it.
     */
    public const string KEY_PREFIX = 'ots:limit:';

    /**
     * The shared password ladder for one address, keyed by its pseudonym.
     */
    public const string SCOPE_PASSWORD = 'pw:a:';

    /**
     * One known browser's own password ladder, keyed by its row id.
     */
    public const string SCOPE_PASSWORD_BROWSER = 'pw:b:';

    /**
     * The one second-factor ladder per account, shared by every surface that
     * checks a factor somebody already holds.
     */
    public const string SCOPE_FACTOR = '2f:';

    /**
     * The enrolment ladder, which is deliberately a different key: somebody
     * enrolling an authenticator whose clock is wrong is not an attacker, and
     * must not be able to fill the counter that guards the account's real
     * factors.
     */
    public const string SCOPE_ENROLMENT = '2fe:';

    /**
     * A fixed-window ceiling, named by what it protects.
     */
    public const string SCOPE_CEILING = 'c:';

    /**
     * How long a ceiling window is, in seconds.
     */
    public const int CEILING_WINDOW_SECONDS = 600;

    /**
     * How many times the enrolment page may be opened per account per window.
     *
     * It creates the unconfirmed factor row on its first call and locks the
     * identity row to do it, so it is a cost rather than a guess. Thirty is a
     * person reloading a page they are confused by, not a script.
     */
    public const int CEILING_ENROLMENT_PAGE = 30;

    /**
     * How many sets of recovery codes may be minted per account per window.
     *
     * Ten bcrypt hashes a set, measured at 1.84 s at the shipped rounds.
     */
    public const int CEILING_RECOVERY_CODES = 5;

    /**
     * How many handoff tokens one account may be issued per window.
     *
     * Each one is a row and a bcrypt hash on the central host.
     */
    public const int CEILING_HANDOFF_ISSUE = 20;

    /**
     * The names of the three ceilings, so a caller cannot invent a fourth by
     * typing a string.
     */
    public const string CEILING_ENROLMENT_PAGE_NAME = 'totp-enrol';

    public const string CEILING_RECOVERY_CODES_NAME = 'recovery-codes';

    public const string CEILING_HANDOFF_ISSUE_NAME = 'handoff-issue';

    /**
     * Refuse while a wait is in force; otherwise charge this attempt, start the
     * wait it causes, and allow it.
     *
     * KEYS[1] is the charge count and KEYS[2] the instant the wait ends.
     * ARGV[1] is now, ARGV[2] the lifetime, ARGV[3] the free allowance, and
     * ARGV[4] onwards the ladder in seconds, last entry repeating.
     *
     * The wait key is written with the same lifetime as the count, which is at
     * least the longest step ({@see AttemptLadder::LIFETIME_SECONDS}), so a wait
     * can never outlive the key recording it.
     */
    private const string LADDER_SCRIPT = <<<'LUA'
        local now = tonumber(ARGV[1])
        local life = tonumber(ARGV[2])
        local free = tonumber(ARGV[3])
        local ends = tonumber(redis.call('get', KEYS[2]) or '0')
        if ends > now then
            return {0, ends - now, 0}
        end
        local charged = redis.call('incr', KEYS[1])
        redis.call('expire', KEYS[1], life)
        local wait = 0
        if charged > free then
            local step = charged - free
            local last = #ARGV - 3
            if step > last then
                step = last
            end
            wait = tonumber(ARGV[3 + step])
            redis.call('set', KEYS[2], now + wait, 'EX', life)
        end
        return {1, 0, wait}
        LUA;

    /**
     * Count one use against a fixed window, and refuse past the ceiling.
     *
     * KEYS[1] is the counter. ARGV[1] is the window and ARGV[2] the ceiling.
     * The window starts at the first use and is not extended, so a ceiling is a
     * cap on work rather than a ladder: it never grows, and it never audits.
     */
    private const string CEILING_SCRIPT = <<<'LUA'
        local used = redis.call('incr', KEYS[1])
        if used == 1 then
            redis.call('expire', KEYS[1], tonumber(ARGV[1]))
        end
        if used > tonumber(ARGV[2]) then
            local left = redis.call('ttl', KEYS[1])
            if left < 1 then
                left = 1
            end
            return {0, left}
        end
        return {1, 0}
        LUA;

    /**
     * @param  Closure(): int  $now  The current Unix timestamp, injected so a
     *                               test can freeze it.
     */
    public function __construct(
        private RedisFactory $redis,
        private ConfigRepository $config,
        private Closure $now,
    ) {}

    /**
     * Charge one attempt against a ladder.
     *
     * @param  string  $suffix  One of the `SCOPE_*` constants followed by a
     *                          pseudonym, an identity id or a row id. Never an
     *                          address and never a cookie value. Assembled by
     *                          {@see LoginGuard}, which is the only caller.
     * @param  int  $free  How many charges are free, from {@see LoginLimits}.
     *
     * @throws LoginLimitUnavailable when Redis could not be reached.
     */
    public function charge(string $suffix, int $free): LoginVerdict
    {
        $key = self::KEY_PREFIX.$suffix;

        $answer = $this->evaluate(
            self::LADDER_SCRIPT,
            [$key.':n', $key.':w'],
            array_merge(
                [($this->now)(), AttemptLadder::LIFETIME_SECONDS, $free],
                AttemptLadder::steps(),
            ),
        );

        if (($answer[0] ?? 0) === 1) {
            return LoginVerdict::allowed($answer[2] ?? 0);
        }

        return LoginVerdict::waiting($answer[1] ?? 1);
    }

    /**
     * Count one use against a ceiling.
     *
     * @param  string  $name  One of the `CEILING_*_NAME` constants.
     * @param  int  $identityId  Resolved on the server, never from input.
     * @param  int  $ceiling  One of the `CEILING_*` constants.
     *
     * @throws LoginLimitUnavailable when Redis could not be reached.
     */
    public function ceiling(string $name, int $identityId, int $ceiling): LoginVerdict
    {
        $answer = $this->evaluate(
            self::CEILING_SCRIPT,
            [self::KEY_PREFIX.self::SCOPE_CEILING.$name.':'.$identityId],
            [self::CEILING_WINDOW_SECONDS, $ceiling],
        );

        if (($answer[0] ?? 0) === 1) {
            return LoginVerdict::allowed(0);
        }

        return LoginVerdict::waiting($answer[1] ?? 1);
    }

    /**
     * Forget one ladder entirely: its charges and its wait.
     *
     * Called for a completed sign-in, for a passed factor, and by the two
     * operator commands. Never for a refusal.
     *
     * A failure here is reported and swallowed rather than thrown: a cleared
     * ladder is a courtesy to the person who has just proved who they are, and
     * refusing a sign-in that has already been audited because a `DEL` did not
     * land would be the one outcome worse than an extra wait.
     */
    public function clear(string $suffix): void
    {
        $key = self::KEY_PREFIX.$suffix;

        try {
            $this->connection()->command('del', [$key.':n', $key.':w']);
        } catch (Throwable $exception) {
            self::reportClassOnly($exception::class);
        }
    }

    /**
     * The literal key in Redis for one ladder, client prefix included.
     *
     * The string an operator passes to `DEL`, and the string the tests read back
     * off the server. Deliberately not assembled anywhere else — the shape
     * {@see MigrationLock::fullKey()} set.
     *
     * @return array{count: string, wait: string}
     */
    public function fullKeys(string $suffix): array
    {
        $prefix = $this->config->get('database.redis.options.prefix');
        $key = (is_string($prefix) ? $prefix : '').self::KEY_PREFIX.$suffix;

        return ['count' => $key.':n', 'wait' => $key.':w'];
    }

    /**
     * Run one script, whichever Redis client is configured.
     *
     * The two clients take `EVAL`'s arguments in different orders and Laravel
     * normalises that on the `eval()` method rather than inside `command()`:
     * `PhpRedisConnection::eval()` reorders to `(script, args, numKeys)` for
     * phpredis, while predis wants `(script, numKeys, keys…, args…)` as written.
     * So the phpredis branch goes through the method and the predis branch
     * through `command()`, which is the call {@see MigrationLock::holder()}
     * already uses on this connection.
     *
     * Both clients prefix the declared keys themselves, which is what keeps the
     * test keyspace separate from a developer's running platform.
     *
     * @param  list<string>  $keys
     * @param  list<int|string>  $arguments
     * @return list<int>
     *
     * @throws LoginLimitUnavailable
     */
    private function evaluate(string $script, array $keys, array $arguments): array
    {
        try {
            // Resolving the connection is inside the try as well: a manager built
            // on configuration it cannot use throws here rather than on the
            // command, and both are the same outage to the person at the screen.
            $connection = $this->connection();

            $answer = $connection instanceof PhpRedisConnection
                ? $connection->eval($script, count($keys), ...array_merge($keys, $arguments))
                : $connection->command('eval', array_merge([$script, count($keys)], $keys, $arguments));
        } catch (Throwable $exception) {
            self::reportClassOnly($exception::class);

            throw LoginLimitUnavailable::storeUnreachable();
        }

        if (! is_array($answer)) {
            self::reportClassOnly(get_debug_type($answer));

            throw LoginLimitUnavailable::storeUnreachable();
        }

        return array_map(self::asInteger(...), array_values($answer));
    }

    /**
     * Report a failure as one line naming a class, and nothing else.
     *
     * **Not `report()`, and that is a rule 11 decision rather than a style one.**
     * `report()` logs the exception object, and Laravel's formatter writes its
     * stack trace — which, for anything thrown underneath
     * {@see VerifyCredentials::verify()}, carries the typed email address as a
     * truncated argument. A driver exception also carries the Redis host and port
     * (AGENTS.md rule 12). So what is written here is a sentence this class
     * composed: the class of what went wrong, and no object, no trace, no
     * arguments, no address and no connection details.
     *
     * The person at the screen gets one sentence that names nothing
     * ({@see LoginLimitUnavailable}).
     */
    private static function reportClassOnly(string $class): void
    {
        Log::error(sprintf(
            'OTS login protection could not count an attempt: the counters answered with [%s]. Sign-in is '
            .'refused until they answer again. No attempt was counted.',
            $class,
        ));
    }

    /**
     * One element of a script's answer as a whole number.
     *
     * Redis returns Lua integers as integers on both clients, and this is the
     * belt to that braces: anything else is read as zero rather than coerced, so
     * a client that one day answers a string cannot be read as a count nobody
     * meant. Zero is the safe reading — it means "not allowed" in the first
     * element and "no wait to report" in the others.
     */
    private static function asInteger(mixed $value): int
    {
        return is_int($value) ? $value : 0;
    }

    private function connection(): Connection
    {
        return $this->redis->connection(MigrationLock::CONNECTION);
    }
}
