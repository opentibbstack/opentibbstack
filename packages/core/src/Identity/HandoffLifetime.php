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
 * How long a handoff token lives (Phase 2 deliverable 3, decision 0024 section
 * 2, task T10).
 *
 * One value, read in one place, asked by the two things that have to agree: the
 * token row's `expires_at`, and the window the browser handle in the practice
 * session is good for (decision 0024 section 3). A handle that outlived its token
 * would be a secret lying around for no reason, and a handle that died first
 * would make a live token unspendable — so neither keeps its own number.
 *
 * ## The clamp, and why a bad value is clamped rather than refused
 *
 * `ots.handoff_token_ttl`, from `OTS_HANDOFF_TOKEN_TTL`, in seconds. Unset means
 * {@see DEFAULT_TTL}. Clamped to {@see MIN_TTL}..{@see MAX_TTL}, which is the
 * shape `Console\MigrationLock::ttl()` already has, including the refusal of a
 * value that is not a whole number of seconds.
 *
 *  - 15 at the bottom, because the handoff is four requests across two hosts and
 *    a slow mobile connection spends seconds on them, not milliseconds.
 *  - 300 at the top, because beyond that the window stops being short and the
 *    audit entry stops meaning that the person was at the keyboard a moment ago.
 *
 * A number outside the range is clamped and not refused, for `MigrationLock`'s
 * reason: an operator who sets 600 has said something sensible about an
 * expectation, and refusing to boot over it would take a platform down for a
 * preference. A value that is not a number at all **is** refused, because that is
 * a typo rather than a preference and reading it as zero would mean every token
 * is already expired.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class HandoffLifetime
{
    /**
     * The lifetime in force when nothing is configured.
     */
    public const int DEFAULT_TTL = 60;

    /**
     * The clamp on a configured lifetime, in seconds.
     */
    public const int MIN_TTL = 15;

    public const int MAX_TTL = 300;

    /**
     * The configuration key holding the lifetime, and the environment variable
     * behind it, named in the refusal so an operator is told what to change
     * rather than where the code looked.
     */
    public const string CONFIG_KEY = 'ots.handoff_token_ttl';

    public const string ENV_KEY = 'OTS_HANDOFF_TOKEN_TTL';

    public function __construct(private ConfigRepository $config) {}

    /**
     * The lifetime in force, in seconds, clamped to
     * {@see MIN_TTL}..{@see MAX_TTL}.
     *
     * @throws RuntimeException when the configured value is not a whole number of
     *                          seconds.
     */
    public function seconds(): int
    {
        $configured = $this->config->get(self::CONFIG_KEY);

        if ($configured === null || $configured === '') {
            return self::DEFAULT_TTL;
        }

        if (! is_int($configured) && ! (is_string($configured) && preg_match('/\A[0-9]+\z/D', $configured) === 1)) {
            throw new RuntimeException(sprintf(
                'Configuration [%s], from environment variable [%s], must be a whole number of seconds.',
                self::CONFIG_KEY,
                self::ENV_KEY,
            ));
        }

        return max(self::MIN_TTL, min(self::MAX_TTL, (int) $configured));
    }
}
