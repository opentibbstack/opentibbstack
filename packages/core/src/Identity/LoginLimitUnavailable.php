<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use OpenTibbStack\Core\Encryption\AddressPseudonym;
use RuntimeException;

/**
 * Login protection could not count this attempt, so the attempt is refused
 * (Phase 2 deliverable 14, decision 0027, task T18).
 *
 * Two causes, one answer, and it **fails closed**:
 *
 *  - the Redis store the wait ladders live on cannot be reached;
 *  - `OTS_PSEUDONYM_KEY` is missing or malformed, which outside `local` and
 *    `testing` is unreachable because {@see AddressPseudonym::assertConfigured()}
 *    refused the boot.
 *
 * Failing open was considered and refused. A platform that stopped counting when
 * its cache went away would turn one restarted Redis, or one `CONFIG SET`, into
 * an unlimited guessing surface against every account at once. `config/cache.php`
 * already states the house rule for this, in the note that removed Laravel's
 * `failover` store: "A cache that cannot be reached is a platform that is down,
 * the same as a landlord database that cannot be reached, and it fails closed
 * (AGENTS.md rule 8)."
 *
 * ## Why it is not `SignInUnavailable`
 *
 * That exception's sentence says signing in is unavailable, which is false for
 * somebody who is already signed in and meets this at `POST /re-authenticate` —
 * decision 0026 section 13 made the same distinction when it added
 * {@see ReAuthenticationUnavailable} rather than reusing the sign-in one. One
 * exception covers every surface here instead, with a sentence that is true on
 * all of them.
 *
 * ## What it may say
 *
 * One sentence of this class's own. Never the driver's message, never a Redis
 * host or port (AGENTS.md rule 12), never the address being attempted and never
 * the value of the key. The operator's copy is the reported exception and the
 * log, and the log names the **setting** when the key is the cause.
 *
 * Internal (decision 0014 section 3) and mapped to a 503 in
 * `skeleton/bootstrap/app.php`, which is {@see SignInUnavailable}'s shape.
 */
final class LoginLimitUnavailable extends RuntimeException
{
    /**
     * The message rendered to the person at the screen.
     */
    public const string MESSAGE = 'Signing in is temporarily unavailable. Nothing about the account was '
        .'changed. Try again shortly.';

    /**
     * What the operator's log is told when the derivation key is the cause.
     *
     * The name of the setting and nothing else. Never the value (AGENTS.md
     * rule 12).
     */
    public const string KEY_REPORT = 'OTS login protection cannot key an attempt: configuration '
        .'[ots.pseudonym_key], from environment variable [OTS_PSEUDONYM_KEY], is missing or is not 64 '
        .'hexadecimal characters. Sign-in is refused until it is set. The value is never logged.';

    public static function storeUnreachable(): self
    {
        return new self(self::MESSAGE);
    }

    public static function pseudonymKeyUnusable(): self
    {
        return new self(self::MESSAGE);
    }
}
