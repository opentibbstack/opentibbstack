<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Encryption;

use InvalidArgumentException;
use OpenTibbStack\Core\Identity\GeneratesTotpCodes;
use SensitiveParameter;

/**
 * RFC 6238 time-based one-time passwords (Phase 2 deliverable 5, decision 0020,
 * task T12).
 *
 * The one class in `OpenTibbStack\Core\Encryption` and the one place in OTS that
 * calls `hash_hmac()`. That allowance is not new: the path
 * `../packages/core/src/Encryption/*` is already the single `allowIn` entry for
 * the function in `skeleton/phpstan-disallowed.neon`, which this task does not
 * touch.
 *
 * ## What this is, and what it is not, under AGENTS.md rule 14
 *
 * Decision 0020 section 2 records the reading and it is not re-argued here: rule
 * 14 governs the encryption of data — ciphers, key handling and keys for data —
 * and a time-based code encrypts nothing, decrypts nothing and touches no key
 * hierarchy. It is a one-way derivation over a stored secret and a time step.
 * Field encryption stays the Phase 3 encryption service's alone, and this class
 * will sit beside it rather than be replaced by it.
 *
 * No cipher, no key derivation and no random-number generator is written here.
 * `hash_hmac()` and `random_bytes()` come from PHP.
 *
 * ## Parameters, and why they are not configurable
 *
 * SHA1, six digits, a thirty-second step. Decision 0020 section 3 fixes them on
 * interoperability and not on preference: several widely deployed authenticator
 * apps ignore the `algorithm` and `digits` parameters of the Key URI format, so
 * any other choice produces an app that silently generates codes the server
 * rejects, with no error anybody can debug. SHA1 is used as an HMAC key over an
 * eight-byte counter, where its collision weakness does not apply, and the
 * output is valid for thirty seconds.
 *
 * They are constants rather than configuration deliberately. A deployment that
 * could change the digit count could lock every already-enrolled authenticator
 * on the platform out at once.
 *
 * ## The secret
 *
 * 20 random bytes, which is 160 bits — RFC 4226 section 4 requires at least 128
 * and recommends 160 — Base32 encoded with no padding, which is 32 characters
 * exactly with no leftover bits. `random_bytes()` and not `Str::random()`: that
 * helper yields letters and digits, not random bytes, and Base32 of a string of
 * letters and digits is not 160 bits of anything.
 *
 * The value this class returns is a **credential**. It is never logged, never
 * put in an exception message, never used in a cache key and never audited
 * (AGENTS.md rules 11 and 12); the exception below names the alphabet and never
 * the value that failed it.
 *
 * Internal (decision 0014 section 3), and `CoreInternal` to Deptrac: the layer
 * map's `CoreInternal` collector takes everything under `OpenTibbStack\Core\`
 * that is not one of the published namespaces, and `Encryption` is not one of
 * them. The published way in is
 * `OpenTibbStack\Core\Contracts\VerifiesSecondFactor`.
 */
final class Totp implements GeneratesTotpCodes
{
    /**
     * The HMAC algorithm. Fixed by decision 0020 section 3.
     */
    public const string ALGORITHM = 'sha1';

    /**
     * How many digits a code has.
     */
    public const int DIGITS = 6;

    /**
     * How many seconds one time step lasts.
     */
    public const int PERIOD = 30;

    /**
     * How many random bytes a secret holds.
     */
    public const int SECRET_BYTES = 20;

    /**
     * The RFC 4648 Base32 alphabet, which is what every authenticator app
     * expects a secret to be written in.
     */
    public const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function newSecret(): string
    {
        return self::encode(random_bytes(self::SECRET_BYTES));
    }

    public function step(int $timestamp): int
    {
        // Integer division, so a negative timestamp truncates towards zero
        // rather than wrapping. Nothing produces one — the clock is Carbon's —
        // and a step is only ever compared with another step from the same
        // function.
        return intdiv($timestamp, self::PERIOD);
    }

    public function codeFor(#[SensitiveParameter] string $secret, int $step): string
    {
        // RFC 4226 section 5.1: the counter is eight bytes, big endian. 'J' is
        // 64-bit unsigned big endian, which is exactly that.
        $hash = hash_hmac(self::ALGORITHM, pack('J', $step), self::decode($secret), binary: true);

        // RFC 4226 section 5.3, dynamic truncation. The low four bits of the
        // last byte choose where to read four bytes from, and the top bit of
        // those four is masked off so the result is a positive 31-bit integer
        // on every platform.
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;

        $truncated = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        // Zero padded to a fixed length, so that a comparison of two codes never
        // short-circuits on length.
        return str_pad(
            (string) ($truncated % (10 ** self::DIGITS)),
            self::DIGITS,
            '0',
            STR_PAD_LEFT,
        );
    }

    public function provisioningUri(
        #[SensitiveParameter] string $secret,
        string $label,
        string $issuer,
    ): string {
        // The issuer appears twice on purpose: in the path, which older apps
        // read, and as a parameter, which current ones prefer. The label is
        // `identity:<id>` and never an address (decision 0020 section 4).
        $query = http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => strtoupper(self::ALGORITHM),
            'digits' => self::DIGITS,
            'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);

        return 'otpauth://totp/'.rawurlencode($issuer).':'.rawurlencode($label).'?'.$query;
    }

    /**
     * Base32 encode, RFC 4648, no padding.
     *
     * Bit string first and chunked second, rather than a table of shifts. It is
     * the slower of the two and it is the one a reviewer can check against the
     * RFC by eye, which for 20 bytes once per enrolment is the right trade.
     */
    private static function encode(#[SensitiveParameter] string $bytes): string
    {
        $bits = '';

        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $encoded = '';

        foreach (str_split($bits, 5) as $chunk) {
            // The final chunk is padded with zero bits, not with '=': an
            // authenticator app is handed a secret with no padding. For 20
            // bytes there is no final chunk to pad, because 160 divides by 5.
            $encoded .= self::ALPHABET[(int) bindec(str_pad($chunk, 5, '0'))];
        }

        return $encoded;
    }

    /**
     * Base32 decode, RFC 4648.
     *
     * Refuses anything off the alphabet rather than decoding it to something.
     * A stored secret is always one this class wrote, so a value that fails here
     * is a hand-edited row, a restored backup or a decryption that produced
     * rubbish — and guessing at it would turn a key-management fault into a
     * silently wrong code.
     *
     * @throws InvalidArgumentException when the value is not Base32. The message
     *                                  names the alphabet and never the value
     *                                  (AGENTS.md rule 11).
     */
    private static function decode(#[SensitiveParameter] string $secret): string
    {
        $upper = strtoupper($secret);

        if ($upper === '' || strspn($upper, self::ALPHABET) !== strlen($upper)) {
            throw new InvalidArgumentException(
                'A TOTP secret is Base32 (RFC 4648, alphabet A-Z and 2-7) with no padding.',
            );
        }

        $bits = '';

        foreach (str_split($upper) as $character) {
            $index = strpos(self::ALPHABET, $character);

            if ($index === false) {
                // Unreachable after the alphabet check above, and kept because
                // strpos() is typed as int|false and a cast would be the one
                // place a future change could hide a real miss.
                throw new InvalidArgumentException(
                    'A TOTP secret is Base32 (RFC 4648, alphabet A-Z and 2-7) with no padding.',
                );
            }

            $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
        }

        $bytes = '';

        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                // A trailing partial byte is the zero padding encode() added and
                // is dropped, which is what RFC 4648 decoding does.
                $bytes .= chr((int) bindec($chunk));
            }
        }

        return $bytes;
    }
}
