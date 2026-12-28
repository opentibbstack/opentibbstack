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
 * How long a signed-in session lives (Phase 2 deliverable 13, decision 0026
 * section 7, task T17).
 *
 * Two numbers, each an operator setting with limits:
 *
 *  - **idle** — how long a session may go without a request that counts as
 *    activity. Default 60 minutes, 5 to 120.
 *  - **absolute** — how long a session may live however busy it is, measured
 *    from the central sign-in. Default 12 hours, 1 to 24.
 *
 * ## Refused, never clamped
 *
 * {@see HandoffLifetime} clamps a number outside its range, because a handoff
 * token's lifetime is a tuning value and a wrong one costs a retry. These two
 * decide how long a session holding access to medical records stays usable, and
 * a platform that quietly served 120 minutes where an operator wrote 600 would be
 * a platform whose security setting is whatever the code felt like. So a value
 * outside the limits, a value that is not a whole number, and an absolute
 * deadline shorter than the idle one are each a refusal that names the variable
 * and the limits — the latter in {@see SessionConfigRules}, which is where every
 * rule about two settings contradicting each other lives.
 *
 * ## Minutes and hours, not seconds
 *
 * The units an operator thinks in. Seconds would make 3600 and 36000 one
 * mistyped zero apart on the setting that decides when a clinic screen locks.
 * Everything inside OTS works in seconds, and these two methods are the
 * conversion.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class SessionDeadlines
{
    /**
     * How long a session may go unused, in minutes.
     */
    public const int DEFAULT_IDLE_MINUTES = 60;

    public const int MIN_IDLE_MINUTES = 5;

    public const int MAX_IDLE_MINUTES = 120;

    /**
     * How long a session may live however busy it is, in hours.
     */
    public const int DEFAULT_ABSOLUTE_HOURS = 12;

    public const int MIN_ABSOLUTE_HOURS = 1;

    public const int MAX_ABSOLUTE_HOURS = 24;

    public const string IDLE_CONFIG_KEY = 'ots.session_idle_minutes';

    public const string IDLE_ENV_KEY = 'OTS_SESSION_IDLE_MINUTES';

    public const string ABSOLUTE_CONFIG_KEY = 'ots.session_absolute_hours';

    public const string ABSOLUTE_ENV_KEY = 'OTS_SESSION_ABSOLUTE_HOURS';

    public function __construct(private ConfigRepository $config) {}

    /**
     * The idle limit, in seconds.
     *
     * @throws RuntimeException when the configured value is not a whole number
     *                          of minutes, or is outside the limits.
     */
    public function idleSeconds(): int
    {
        return $this->minutes() * 60;
    }

    /**
     * The absolute limit, in seconds.
     *
     * @throws RuntimeException when the configured value is not a whole number
     *                          of hours, or is outside the limits.
     */
    public function absoluteSeconds(): int
    {
        return $this->hours() * 3600;
    }

    /**
     * The idle limit as an operator wrote it.
     *
     * @throws RuntimeException
     */
    public function minutes(): int
    {
        return $this->setting(
            self::IDLE_CONFIG_KEY,
            self::IDLE_ENV_KEY,
            self::DEFAULT_IDLE_MINUTES,
            self::MIN_IDLE_MINUTES,
            self::MAX_IDLE_MINUTES,
            'minutes',
        );
    }

    /**
     * The absolute limit as an operator wrote it.
     *
     * @throws RuntimeException
     */
    public function hours(): int
    {
        return $this->setting(
            self::ABSOLUTE_CONFIG_KEY,
            self::ABSOLUTE_ENV_KEY,
            self::DEFAULT_ABSOLUTE_HOURS,
            self::MIN_ABSOLUTE_HOURS,
            self::MAX_ABSOLUTE_HOURS,
            'hours',
        );
    }

    /**
     * One setting, read and checked.
     *
     * Unset and the empty string are the default: "unset" and "set to nothing"
     * are different statements, and this is the one setting where both mean the
     * same thing because there is nothing an empty value could sensibly ask for
     * ({@see HandoffLifetime} reads them the same way).
     *
     * @throws RuntimeException
     */
    private function setting(
        string $key,
        string $variable,
        int $default,
        int $minimum,
        int $maximum,
        string $unit,
    ): int {
        $configured = $this->config->get($key);

        if ($configured === null || $configured === '') {
            return $default;
        }

        if (! is_int($configured) && ! (is_string($configured) && preg_match('/\A[0-9]+\z/D', $configured) === 1)) {
            throw new RuntimeException(sprintf(
                'OTS refuses to boot: configuration [%s], from environment variable [%s], must be a whole number of '
                .'%s between %d and %d. It is not clamped: this value decides how long a session holding access to '
                .'medical records stays usable (MASTERPLAN.md Phase 2 deliverable 13).',
                $key,
                $variable,
                $unit,
                $minimum,
                $maximum,
            ));
        }

        $value = (int) $configured;

        if ($value < $minimum || $value > $maximum) {
            throw new RuntimeException(sprintf(
                'OTS refuses to boot: configuration [%s], from environment variable [%s], is [%d] %s. It must be '
                .'between %d and %d %s. It is not clamped, for the reason the refusal above gives.',
                $key,
                $variable,
                $value,
                $unit,
                $minimum,
                $maximum,
                $unit,
            ));
        }

        return $value;
    }
}
