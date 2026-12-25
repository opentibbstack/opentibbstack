<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Closure;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Str;
use Throwable;

/**
 * The hash a sign-in compares against when there is no real one (Phase 2
 * deliverable 3, task T9).
 *
 * A sign-in must cost exactly one hash comparison whatever the answer, or the
 * platform tells a stranger which addresses hold accounts by how long it takes
 * to refuse them. An address no account holds, an account with no password yet
 * and an account whose stored value is not a bcrypt hash at all are all
 * compared against this instead, and the result is discarded.
 *
 * ## Why it is cached and not memoised
 *
 * A first draft held it on this object, which is a singleton — and a singleton
 * under PHP-FPM lives for **one request**. Every refusal would then have paid
 * `make()` *plus* `check()` against one `check()` for a known account, which is
 * the leak this class exists to close, only louder: hashing is the expensive
 * operation and the dummy path would have done twice as much of it.
 *
 * So the hash is kept in the application cache with no expiry. It is computed on
 * the first miss and read on every attempt after that, including in another
 * process. Writing it to the cache gives nothing away: it is a hash of a random
 * string that nothing records, so it is not a credential for any account and
 * cannot be made into one.
 *
 * ## The cost is part of the key
 *
 * The key carries the hashing driver and the bcrypt cost, because a dummy hash
 * made at a different cost takes a different time to compare — which would put
 * the timing difference back, at the one moment nobody would look for it (the
 * day somebody raises `BCRYPT_ROUNDS`). A changed cost is a different key and a
 * fresh computation.
 *
 * ## When the cache is unreachable
 *
 * It computes one. That attempt costs two hashes instead of one, which is a
 * timing difference during a cache outage, and the alternative — refusing every
 * sign-in while Redis is down, or comparing against nothing and answering
 * instantly — is worse in both directions. The window is an operator's outage
 * and not an attacker's choice, and it is written down rather than discovered.
 *
 * Internal (decision 0014 section 3).
 */
final class DummyCredential
{
    /**
     * The cache key, before the driver and cost are appended.
     *
     * Not tenant-scoped by hand: sign-in runs on a central host, where no tenant
     * is current, so `SwitchTenantCache` leaves the central prefix in place and
     * AGENTS.md rule 8 is satisfied by the prefix mechanism rather than by a
     * second one here.
     */
    public const string CACHE_KEY = 'ots:sign-in:dummy';

    /**
     * How long the random string behind the hash is, in characters.
     *
     * Far past anything a comparison depends on. The value is thrown away as
     * soon as it is hashed and is never stored, so its only job is to be
     * unguessable in the window between being generated and being forgotten.
     */
    private const int SECRET_LENGTH = 48;

    /**
     * @param  Closure(): Repository  $cache  The cache store, as a factory, so
     *                                        that constructing this class costs
     *                                        nothing and resolving the store
     *                                        happens on the first attempt.
     * @param  Closure(): string  $keySuffix  What makes two hashing
     *                                        configurations two keys: the driver
     *                                        and the cost.
     */
    public function __construct(
        private readonly Hasher $hasher,
        private readonly Closure $cache,
        private readonly Closure $keySuffix,
    ) {}

    /**
     * The key this installation's dummy hash is stored under.
     */
    public function cacheKey(): string
    {
        return self::CACHE_KEY.':'.($this->keySuffix)();
    }

    /**
     * A hash to compare a typed password against, costing the same as a real
     * one.
     */
    public function hash(): string
    {
        try {
            $cached = ($this->cache)()->get($this->cacheKey());

            if ($this->isUsable($cached)) {
                return $cached;
            }

            $fresh = $this->make();

            ($this->cache)()->forever($this->cacheKey(), $fresh);

            return $fresh;
        } catch (Throwable) {
            // The cache is unreachable, or holds something this cannot use. See
            // the class docblock: one extra hash beats refusing a sign-in.
            return $this->make();
        }
    }

    /**
     * Whether a cached value can stand in for a real hash.
     *
     * Checked rather than trusted: a cache entry is shared state, and a value
     * that is not a hash would make `check()` throw instead of answering, which
     * would turn an outage into a 500 on the sign-in screen.
     *
     * @phpstan-assert-if-true non-empty-string $value
     */
    private function isUsable(mixed $value): bool
    {
        return is_string($value)
            && $value !== ''
            && $this->hasher->info($value)['algo'] !== null;
    }

    private function make(): string
    {
        // Str::random is random_bytes underneath. The banned generators are
        // rand(), mt_rand() and uniqid() (phpstan-disallowed.neon).
        return $this->hasher->make(Str::random(self::SECRET_LENGTH));
    }
}
