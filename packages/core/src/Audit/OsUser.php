<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Audit;

use Closure;

/**
 * The operating-system account the current process really runs as (task T-A2).
 *
 * This is the label on a `cli` audit entry: before OTS has accounts of its own
 * (Phase 2), the only identity behind `php artisan ots:tenant-suspend` is the
 * shell the human typed it into.
 *
 * ## Not get_current_user()
 *
 * `get_current_user()` returns the owner of the running *script file*, not the
 * user running it. On a normal deployment every PHP file is owned by the
 * deploy account, so every command from every operator would be labelled with
 * that one name and the audit log would say nothing about who did anything.
 * It is also the obvious-looking call, which is why it is named here: whoever
 * simplifies this class should know what it would break.
 *
 * ## How the real account is found
 *
 *  - On Linux, from the process's effective user id, through the password
 *    database: `posix_geteuid()` then `posix_getpwuid()`. Effective rather than
 *    real, because that is the identity the process acts with. This is the one
 *    that matters in production.
 *  - On Windows, from the environment: `USERNAME`, prefixed with `USERDOMAIN`
 *    when the machine is domain-joined, which is how Windows itself names an
 *    account. There is no POSIX extension on Windows, and development runs on
 *    Windows.
 *  - Failing both, from `LOGNAME` and then `USER`, the POSIX environment
 *    variables a login shell sets. These are a fallback and nothing more: the
 *    environment is writable by the process, so a determined operator can lie
 *    to it. So can `sudo -u`. The audit log records who the system believed was
 *    acting, which is all any label can do; the controls that stop the lie
 *    being useful are access control and the server's own accounting.
 *  - Failing everything, the literal `unknown`, because an entry with no actor
 *    label is worse than an entry that admits it does not know.
 *
 * ## Why the lookups are injected
 *
 * The OS family and both lookups arrive as constructor arguments, so a test can
 * drive the Windows branch on Linux and the POSIX branch on Windows. Platform
 * behaviour that can only be tested on its own platform is platform behaviour
 * that is tested on neither, since CI runs one of the two and development the
 * other. `forThisMachine()` is the wiring for the real thing.
 */
final readonly class OsUser
{
    /**
     * The label of last resort.
     */
    public const string UNKNOWN = 'unknown';

    /**
     * How long a label may be.
     *
     * The column is encrypted text, so this is not a column limit. It bounds
     * one audit row: an environment variable is attacker-influenced in the
     * sense that whoever runs the process sets it, and a megabyte of it has no
     * business in the audit log.
     */
    public const int MAX_LENGTH = 190;

    /**
     * @param  string  $osFamily  As `PHP_OS_FAMILY` reports it.
     * @param  Closure(string): ?string  $environment  Reads one environment
     *                                                 variable, or null.
     * @param  Closure(): ?string  $posixName  The effective user's account
     *                                         name, or null where there is no
     *                                         POSIX extension.
     */
    public function __construct(
        private string $osFamily,
        private Closure $environment,
        private Closure $posixName,
    ) {}

    /**
     * The real thing, wired to this machine.
     */
    public static function forThisMachine(): self
    {
        return new self(
            PHP_OS_FAMILY,
            static function (string $variable): ?string {
                $value = getenv($variable);

                return is_string($value) && $value !== '' ? $value : null;
            },
            static function (): ?string {
                if (! function_exists('posix_geteuid') || ! function_exists('posix_getpwuid')) {
                    return null;
                }

                $account = posix_getpwuid(posix_geteuid());

                if ($account === false) {
                    return null;
                }

                return $account['name'] === '' ? null : $account['name'];
            },
        );
    }

    /**
     * The label to store on a `cli` audit entry.
     *
     * Always a non-empty string. The result is not cached: a long-running
     * process does not change account, and one lookup per audit entry is
     * cheaper than reasoning about a stale one.
     */
    public function label(): string
    {
        $label = $this->osFamily === 'Windows'
            ? $this->windowsAccount()
            : ($this->posixName)();

        $label ??= ($this->environment)('LOGNAME') ?? ($this->environment)('USER') ?? self::UNKNOWN;

        return mb_substr($label, 0, self::MAX_LENGTH);
    }

    /**
     * `DOMAIN\user` where the machine is domain-joined, `user` otherwise.
     */
    private function windowsAccount(): ?string
    {
        $user = ($this->environment)('USERNAME');

        if ($user === null) {
            return null;
        }

        $domain = ($this->environment)('USERDOMAIN');

        return $domain === null ? $user : $domain.'\\'.$user;
    }
}
