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
 * How many attempts are free before a wait starts (Phase 2 deliverable 14,
 * decision 0027, task T18).
 *
 * Two numbers, each an operator setting with limits:
 *
 *  - **password** — `OTS_LOGIN_PASSWORD_FREE_ATTEMPTS`, default 5, limits 3 to
 *    10. How many `POST /sign-in` attempts one account may make before the next
 *    one starts a wait.
 *  - **second factor** — `OTS_LOGIN_FACTOR_FREE_ATTEMPTS`, default 3, limits 1
 *    to 10. The same, for the shared second-factor counter and for the separate
 *    enrolment ladder beside it.
 *
 * ## Refused, never clamped
 *
 * {@see SessionDeadlines}' rule, applied for its reason. {@see HandoffLifetime}
 * clamps because a handoff token's lifetime is a tuning value and a wrong one
 * costs a retry; these two decide how many guesses somebody gets at a credential
 * that reaches medical records, and a platform that quietly allowed five where
 * an operator wrote fifty is a platform whose security setting is whatever the
 * code felt like. So a value outside the limits and a value that is not a whole
 * number are each a refusal that names the variable and the limits.
 *
 * ## What is not here
 *
 * The ladder itself — 60, 120, 240, 480 and then 900 seconds for ever — is
 * {@see AttemptLadder}'s constants and is not configurable, for the reason
 * decision 0026 section 13 gives for the 300-second recent-factor window: a
 * configurable ladder would need its own range, its own refusal and its own rule
 * about how it relates to every other number here, and nothing asks for it.
 * Neither is the ladder's 24-hour lifetime, nor the three ceilings, nor whether a
 * refused attempt is audited. There is no setting that switches login protection
 * off.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class LoginLimits
{
    /**
     * How many password attempts are free, when nothing is configured.
     */
    public const int DEFAULT_PASSWORD_FREE_ATTEMPTS = 5;

    public const int MIN_PASSWORD_FREE_ATTEMPTS = 3;

    public const int MAX_PASSWORD_FREE_ATTEMPTS = 10;

    /**
     * How many second-factor attempts are free, when nothing is configured.
     *
     * Lower than the password allowance on purpose: a six-digit code is three
     * valid codes in a million and is retyped from a screen, where a password is
     * typed from memory.
     */
    public const int DEFAULT_FACTOR_FREE_ATTEMPTS = 3;

    public const int MIN_FACTOR_FREE_ATTEMPTS = 1;

    public const int MAX_FACTOR_FREE_ATTEMPTS = 10;

    public const string PASSWORD_CONFIG_KEY = 'ots.login_password_free_attempts';

    public const string PASSWORD_ENV_KEY = 'OTS_LOGIN_PASSWORD_FREE_ATTEMPTS';

    public const string FACTOR_CONFIG_KEY = 'ots.login_factor_free_attempts';

    public const string FACTOR_ENV_KEY = 'OTS_LOGIN_FACTOR_FREE_ATTEMPTS';

    public function __construct(private ConfigRepository $config) {}

    /**
     * How many password attempts are free per ladder.
     *
     * @throws RuntimeException when the configured value is not a whole number,
     *                          or is outside the limits.
     */
    public function passwordFreeAttempts(): int
    {
        return $this->setting(
            self::PASSWORD_CONFIG_KEY,
            self::PASSWORD_ENV_KEY,
            self::DEFAULT_PASSWORD_FREE_ATTEMPTS,
            self::MIN_PASSWORD_FREE_ATTEMPTS,
            self::MAX_PASSWORD_FREE_ATTEMPTS,
        );
    }

    /**
     * How many second-factor attempts are free per ladder.
     *
     * @throws RuntimeException
     */
    public function factorFreeAttempts(): int
    {
        return $this->setting(
            self::FACTOR_CONFIG_KEY,
            self::FACTOR_ENV_KEY,
            self::DEFAULT_FACTOR_FREE_ATTEMPTS,
            self::MIN_FACTOR_FREE_ATTEMPTS,
            self::MAX_FACTOR_FREE_ATTEMPTS,
        );
    }

    /**
     * Read both, so a boot refusal reports either without a caller asking twice.
     *
     * @throws RuntimeException
     */
    public function assertUsable(): void
    {
        $this->passwordFreeAttempts();
        $this->factorFreeAttempts();
    }

    /**
     * One setting, read and checked.
     *
     * Unset and the empty string are the default, which is how
     * {@see SessionDeadlines::setting()} and {@see HandoffLifetime} already read
     * a number: there is nothing an empty value could sensibly ask for.
     *
     * @throws RuntimeException
     */
    private function setting(
        string $key,
        string $variable,
        int $default,
        int $minimum,
        int $maximum,
    ): int {
        $configured = $this->config->get($key);

        if ($configured === null || $configured === '') {
            return $default;
        }

        if (! is_int($configured) && ! (is_string($configured) && preg_match('/\A[0-9]+\z/D', $configured) === 1)) {
            throw new RuntimeException(sprintf(
                'OTS refuses to boot: configuration [%s], from environment variable [%s], must be a whole number '
                .'between %d and %d. It is not clamped: this value decides how many guesses somebody gets at a '
                .'credential that reaches medical records (MASTERPLAN.md Phase 2 deliverable 14).',
                $key,
                $variable,
                $minimum,
                $maximum,
            ));
        }

        $value = (int) $configured;

        if ($value < $minimum || $value > $maximum) {
            throw new RuntimeException(sprintf(
                'OTS refuses to boot: configuration [%s], from environment variable [%s], is [%d]. It must be '
                .'between %d and %d. It is not clamped, for the reason the refusal above gives.',
                $key,
                $variable,
                $value,
                $minimum,
                $maximum,
            ));
        }

        return $value;
    }
}
