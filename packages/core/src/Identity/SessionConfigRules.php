<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use RuntimeException;

/**
 * The settings that decide a session's life may not contradict each other
 * (Phase 2 deliverable 13, decision 0026 section 7, task T17).
 *
 * A boot refusal, in the shape `Tenancy\SessionCookieScope` set: a static
 * asserter called from a provider's `boot()`, naming the environment variable an
 * operator has to change rather than the place the code looked.
 *
 * ## `session.lifetime` is the store, measured and not assumed
 *
 * It is not a third deadline. In Laravel 13.46.0 it is **the Redis TTL and the
 * cookie expiry**, both re-armed on every request:
 * `Illuminate\Session\CacheBasedSessionHandler::write()` is
 * `$this->cache->put($id, $data, $this->minutes * 60)` with `$minutes` taken from
 * `session.lifetime` by `SessionManager::createCacheHandler()`, and
 * `Illuminate\Session\Middleware\StartSession::addCookieToResponse()` sets the
 * cookie to expire at `now + session.lifetime * 60`. `Store::save()` runs on
 * every request with no dirty check, so both slide.
 *
 * So `session.lifetime` is the outer bound the idle limit must sit inside. An
 * idle limit larger than it would never fire: the store would drop the session
 * first, the application would never see the request that proves the rule, and
 * the end would be silent, unaudited and indistinguishable from a cold browser.
 * It also costs the person the one thing the sentence is for — a practice host
 * whose session has gone from Redis answers the neutral not-found page, because
 * there is nothing left to recognise.
 *
 * The **absolute** limit needs no relation to `session.lifetime` at all, and
 * that is not an oversight: the TTL slides, so a session in use for twelve hours
 * re-arms a one-day TTL on every request. What it does need is to be at least
 * the idle limit, or the idle limit is unreachable and one of the two numbers is
 * a typo.
 *
 * Internal (decision 0014 section 3).
 */
final class SessionConfigRules
{
    /**
     * The configuration key holding the store's own lifetime.
     */
    public const string LIFETIME_CONFIG_KEY = 'session.lifetime';

    /**
     * The environment variable behind it.
     */
    public const string LIFETIME_ENV_KEY = 'SESSION_LIFETIME';

    private function __construct() {}

    /**
     * Accept the configured deadlines, or throw.
     *
     * Reads the two OTS settings through {@see SessionDeadlines}, so a value
     * outside its limits or one that is not a whole number is refused there
     * first, by the same boot call.
     *
     * @param  ConfigRepository  $config  The one repository every number here is
     *                                    read from: the two OTS deadlines and the
     *                                    session store's own lifetime.
     *
     * @throws RuntimeException when the two deadlines contradict each other, or
     *                          when the session store would expire a session
     *                          before the idle limit could.
     */
    public static function assertCoherent(ConfigRepository $config): void
    {
        // Built from the repository that was handed in, rather than taken from the
        // container: one repository decides every number this method compares, so
        // a caller cannot be looking at two.
        $deadlines = new SessionDeadlines($config);

        $idle = $deadlines->idleSeconds();
        $absolute = $deadlines->absoluteSeconds();

        if ($absolute < $idle) {
            throw new RuntimeException(sprintf(
                'OTS refuses to boot: the absolute session limit [%s=%d hours] is shorter than the idle limit '
                .'[%s=%d minutes], so the idle limit could never fire and one of the two is a typo. The absolute '
                .'limit is %d to %d hours and the idle limit is %d to %d minutes (MASTERPLAN.md Phase 2 '
                .'deliverable 13).',
                SessionDeadlines::ABSOLUTE_ENV_KEY,
                $deadlines->hours(),
                SessionDeadlines::IDLE_ENV_KEY,
                $deadlines->minutes(),
                SessionDeadlines::MIN_ABSOLUTE_HOURS,
                SessionDeadlines::MAX_ABSOLUTE_HOURS,
                SessionDeadlines::MIN_IDLE_MINUTES,
                SessionDeadlines::MAX_IDLE_MINUTES,
            ));
        }

        $lifetime = $config->get(self::LIFETIME_CONFIG_KEY);

        if (! is_int($lifetime) || $lifetime < 1) {
            throw new RuntimeException(sprintf(
                'OTS refuses to boot: configuration [%s], from environment variable [%s], must be a positive whole '
                .'number of minutes. It is the session store\'s own lifetime: the Redis TTL and the cookie expiry '
                .'are both built from it.',
                self::LIFETIME_CONFIG_KEY,
                self::LIFETIME_ENV_KEY,
            ));
        }

        if ($lifetime * 60 < $idle) {
            throw new RuntimeException(sprintf(
                'OTS refuses to boot: the session store\'s lifetime [%s=%d minutes] is shorter than the idle limit '
                .'[%s=%d minutes]. The store would drop a session before the idle rule could end it, so the end '
                .'would be silent and unaudited, and a practice host would answer the neutral not-found page instead '
                .'of sending the person back to sign in. Raise %s, or lower %s.',
                self::LIFETIME_ENV_KEY,
                $lifetime,
                SessionDeadlines::IDLE_ENV_KEY,
                $deadlines->minutes(),
                self::LIFETIME_ENV_KEY,
                SessionDeadlines::IDLE_ENV_KEY,
            ));
        }
    }
}
