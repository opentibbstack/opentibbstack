<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Encryption;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use OpenTibbStack\Core\Identity\EmailAddressInput;
use OpenTibbStack\Core\Identity\LoginLimitUnavailable;
use RuntimeException;
use SensitiveParameter;

/**
 * A stable, unguessable handle for one email address (Phase 2 deliverable 14,
 * decision 0027, proposal 0007, task T18).
 *
 * Login protection has to make an address that holds no account behave exactly
 * like one that does: the same waits, the same status, the same body, the same
 * hash cost. That needs a per-address counter in Redis for an address with no
 * identity id, and therefore a key derived from the address itself. Three ways
 * of deriving one were available and two are forbidden:
 *
 *  - the folded address in a cache key is AGENTS.md rule 11 outright;
 *  - an **unkeyed** digest is rule 11 in practice, because the address space is
 *    enumerable: anybody who can read the keyspace can confirm any address they
 *    can guess;
 *  - a **keyed** digest is what this class is, and it needed proposal 0007,
 *    which Max accepted on 2026-12-28.
 *
 * ## Why this is the second class in `OpenTibbStack\Core\Encryption`
 *
 * Decision 0020 section 2 permitted exactly one class here, {@see Totp}, and
 * said that "Any other use of a primitive outside the encryption service needs
 * its own decision." Proposal 0007 is that decision. The reading of AGENTS.md
 * rule 14 is unchanged and is not re-argued: rule 14 governs the encryption of
 * data — ciphers, key handling and keys for data — and this class encrypts
 * nothing, decrypts nothing and touches no key hierarchy. It is a one-way
 * derivation whose output is thrown away when a Redis key expires.
 *
 * `skeleton/phpstan-disallowed.neon` is not touched: the path
 * `../packages/core/src/Encryption/*` is already the single `allowIn` entry for
 * `hash_hmac()`, so this file needs no new entry and gets none.
 * `skeleton/tests/Isolation/IsolationRegistry.php` is touched, because its
 * witness for the per-tenant key surface measured that this folder held nothing
 * but `Totp.php`; it now names both files, and still trips the moment Phase 3's
 * encryption service lands beside them.
 *
 * ## The key
 *
 * `OTS_PSEUDONYM_KEY`, 64 hexadecimal characters, which is 32 bytes. It is
 * **not** `APP_KEY` and is not any data key: losing it costs one reset of every
 * wait ladder and nothing else, which is the property that makes it a different
 * kind of secret from the ones decision 0005 governs. It never goes in the
 * database, the repository, a log line or error output (AGENTS.md rule 12) —
 * {@see assertConfigured()} and {@see LoginLimitUnavailable} name the **setting**
 * and never the value.
 *
 * It must be the same on every application server. Two servers with two keys
 * give one address two ladders, which halves every limit on this page.
 *
 * ## The message carries a purpose
 *
 * {@see PURPOSE} is prefixed to the folded address, so a pseudonym derived here
 * can never equal a digest some later caller derives from the same key for a
 * different reason. One key, one purpose per label, and a second purpose needs a
 * second label rather than a second key.
 *
 * ## Truncation
 *
 * 16 of the 32 output bytes, hex encoded: 32 characters and 128 bits. The output
 * is a cache-key handle and not a credential; nothing is authenticated by it, so
 * second-preimage resistance at 128 bits is far beyond what a Redis key needs,
 * and a shorter key is a shorter line in a keyspace an operator reads.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class AddressPseudonym
{
    /**
     * The configuration key holding the derivation key.
     */
    public const string CONFIG_KEY = 'ots.pseudonym_key';

    /**
     * The environment variable behind it.
     */
    public const string ENV_KEY = 'OTS_PSEUDONYM_KEY';

    /**
     * How long the key is, in hexadecimal characters. 64 is 32 bytes.
     */
    public const int KEY_CHARACTERS = 64;

    /**
     * What this key is for, inside the message rather than beside it.
     */
    public const string PURPOSE = 'ots:login-pseudonym:v1';

    /**
     * The handle every address that is not an address shares.
     *
     * Deliberately not a derivation: there is nothing to derive from, because
     * {@see EmailAddressInput} refused the value
     * before this class was asked. One fixed handle means `email[]=x`, a blank
     * field and three kilobytes of invalid UTF-8 all queue behind one ladder
     * instead of each getting their own.
     *
     * It cannot collide with a derived pseudonym, which is 32 hexadecimal
     * characters.
     */
    public const string MALFORMED = 'malformed';

    public function __construct(private ConfigRepository $config) {}

    /**
     * Refuse to boot when the key is missing or malformed.
     *
     * A boot refusal in the shape `Identity\SessionConfigRules` set: a static
     * asserter called from a provider's `boot()`, naming the environment variable
     * an operator has to change rather than the place the code looked.
     *
     * Relaxed in `local` and `testing`, where a developer who has not set it
     * still gets a working platform everywhere but the sign-in screen — which
     * answers 503 and logs the name of the setting. Outside those two it is a
     * refusal, because a platform whose login protection cannot key an unknown
     * address is a platform with no login protection for an unknown address.
     *
     * @param  string  $environment  The application environment.
     * @param  list<string>  $relaxed  The environments a missing or malformed key
     *                                 does not refuse to boot in. Handed in
     *                                 rather than declared here, so that
     *                                 `Tenancy\RedisRequirements::RELAXED_ENVIRONMENTS`
     *                                 stays the one answer to "which
     *                                 environments are relaxed".
     *
     * @throws RuntimeException when the key is unusable and the environment is
     *                          not a relaxed one.
     */
    public static function assertConfigured(string $environment, ConfigRepository $config, array $relaxed): void
    {
        if (self::usableKey($config->get(self::CONFIG_KEY)) !== null) {
            return;
        }

        if (in_array($environment, $relaxed, true)) {
            return;
        }

        throw new RuntimeException(sprintf(
            'OTS refuses to boot: configuration [%s], from environment variable [%s], must be exactly %d '
            .'hexadecimal characters. It keys the handle that lets a wait apply to an address no account holds, '
            .'so without it login protection cannot treat an unknown address like a known one (MASTERPLAN.md '
            .'Phase 2 deliverable 14). Generate one with: php -r "echo bin2hex(random_bytes(32));" and set the '
            .'same value on every application server. The value is never printed here.',
            self::CONFIG_KEY,
            self::ENV_KEY,
            self::KEY_CHARACTERS,
        ));
    }

    /**
     * The handle for one folded address.
     *
     * The argument is an email address, classified `encrypted + searchable`
     * (decision 0017). It is never logged, never put in an exception message and
     * never written to an audit row; what leaves this method is a one-way
     * derivation of it.
     *
     * @param  string  $address  A value that has already passed
     *                           {@see EmailAddressInput} and been folded by it.
     *                           Folding first is what makes two spellings of one
     *                           address share a ladder.
     *
     * @throws LoginLimitUnavailable when the key is missing or malformed, which
     *                               outside `local` and `testing` is unreachable
     *                               because {@see assertConfigured()} refused the
     *                               boot.
     */
    public function for(#[SensitiveParameter] string $address): string
    {
        $key = self::usableKey($this->config->get(self::CONFIG_KEY));

        if ($key === null) {
            throw LoginLimitUnavailable::pseudonymKeyUnusable();
        }

        return substr(hash_hmac('sha256', self::PURPOSE.'|'.$address, $key), 0, 32);
    }

    /**
     * The key as raw bytes, or null when it cannot be used.
     *
     * Read on every call rather than cached on the instance, so that a test can
     * change the configuration and a long-running worker cannot hold a key an
     * operator has rotated.
     */
    private static function usableKey(mixed $configured): ?string
    {
        if (! is_string($configured) || strlen($configured) !== self::KEY_CHARACTERS) {
            return null;
        }

        if (preg_match('/\A[0-9a-fA-F]+\z/D', $configured) !== 1) {
            return null;
        }

        $bytes = hex2bin($configured);

        return $bytes === false ? null : $bytes;
    }
}
