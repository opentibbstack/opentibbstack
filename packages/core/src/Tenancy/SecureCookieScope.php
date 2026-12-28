<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use RuntimeException;

/**
 * The session cookie travels over HTTPS and stays same-site (Phase 2
 * deliverable 13, decision 0026 section 10, task T17).
 *
 * The second half of {@see SessionCookieScope}, which decides **which hosts** the
 * cookie reaches and whose docblock hands this one to deliverable 13 by name:
 * "`session.secure` … is correct for local HTTP development and wrong in
 * production, and it is a deployment-hardening rule rather than something
 * sign-in introduces".
 *
 * Two separate files on purpose: that one is about scope and is absolute, this
 * one is about transport and has to be relaxed where there is no TLS at all.
 *
 * ## Relaxed in two environments and nowhere else
 *
 * `local` and `testing`, the list {@see RedisRequirements::RELAXED_ENVIRONMENTS}
 * already defines for the same reason — a developer machine serves plain HTTP and
 * a cookie marked secure would never come back, so every sign-in would appear to
 * work and no session would survive a redirect. No exemption for a console
 * process: the setting is read from configuration, not from a request.
 *
 * ## `same_site` must stay `lax`
 *
 * It is load bearing rather than a preference. The handoff's fourth leg is a
 * cross-host POST from the central host into a practice host carrying that
 * practice's own session cookie, and `lax` is what sends it (decision 0024
 * section 6). `strict` would drop the cookie and break the handoff; `none` would
 * send it on any cross-site POST, and the handoff exchange is the one path in OTS
 * exempt from the CSRF check — the browser handle is what replaces the token, and
 * under `none` a forged cross-site POST would arrive carrying the session that
 * holds it.
 *
 * Internal (decision 0014 section 3).
 */
final class SecureCookieScope
{
    /**
     * The environments where plain HTTP is expected.
     *
     * The same two {@see RedisRequirements} relaxes, named from there so the two
     * walls cannot drift apart.
     *
     * @var list<string>
     */
    public const array RELAXED_ENVIRONMENTS = RedisRequirements::RELAXED_ENVIRONMENTS;

    public const string SECURE_CONFIG_KEY = 'session.secure';

    public const string SECURE_ENV_KEY = 'SESSION_SECURE_COOKIE';

    public const string SAME_SITE_CONFIG_KEY = 'session.same_site';

    public const string SAME_SITE_ENV_KEY = 'SESSION_SAME_SITE';

    /**
     * The one value `same_site` may hold.
     */
    public const string SAME_SITE = 'lax';

    private function __construct() {}

    /**
     * Accept the configured cookie flags, or throw.
     *
     * @param  mixed  $secure  Whatever configuration holds, including null when
     *                         the environment variable is not set. Laravel's
     *                         `env()` casts only `true`, `false`, `(true)`,
     *                         `(false)`, `empty` and `null`, so the string `"1"`
     *                         is refused rather than honoured: a cookie flag set
     *                         by a typo is not a flag anybody chose
     *                         (`Identity\PasskeyScope`'s rule).
     * @param  mixed  $sameSite  Whatever configuration holds.
     *
     * @throws RuntimeException when the session cookie would travel over plain
     *                          HTTP outside a relaxed environment, or would be
     *                          sent cross-site.
     */
    public static function assertSecure(string $environment, mixed $secure, mixed $sameSite): void
    {
        if ($sameSite !== self::SAME_SITE) {
            throw new RuntimeException(sprintf(
                'OTS refuses to boot: configuration [%s], from environment variable [%s], is [%s] and must be [%s]. '
                .'`strict` drops the session cookie on the handoff\'s cross-host POST and breaks entering a '
                .'practice; `none` sends it on any cross-site POST, and that POST is the one path in OTS exempt '
                .'from the CSRF check (decision 0024 section 6).',
                self::SAME_SITE_CONFIG_KEY,
                self::SAME_SITE_ENV_KEY,
                is_string($sameSite) ? $sameSite : get_debug_type($sameSite),
                self::SAME_SITE,
            ));
        }

        if (in_array($environment, self::RELAXED_ENVIRONMENTS, true)) {
            return;
        }

        if ($secure === true) {
            return;
        }

        throw new RuntimeException(sprintf(
            'OTS refuses to boot: configuration [%s], from environment variable [%s], is [%s] and must be true in '
            .'the [%s] environment. The session cookie carries a signed-in identity, and a cookie that is not marked '
            .'secure is sent over plain HTTP where anybody on the path can read it. Set %s=true. This guard is '
            .'relaxed in the %s environments only, where there is no TLS to mark it for (decision 0002, '
            .'MASTERPLAN.md Phase 2 deliverable 13).',
            self::SECURE_CONFIG_KEY,
            self::SECURE_ENV_KEY,
            $secure === null ? 'not set' : (is_scalar($secure) ? var_export($secure, true) : get_debug_type($secure)),
            $environment,
            self::SECURE_ENV_KEY,
            implode(' and ', self::RELAXED_ENVIRONMENTS),
        ));
    }
}
