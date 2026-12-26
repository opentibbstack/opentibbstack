<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use SensitiveParameter;

/**
 * One recovery code (Phase 2 deliverable 5, decision 0023 section 1, task T14).
 *
 * 15 bytes from `random_bytes()`, Base32 (RFC 4648) with no padding, which is
 * exactly 24 characters: 120 bits divides by 5 with nothing left over, so there
 * is no `=` for a person to mistype. Base32 and not hexadecimal, because the
 * same 120 bits take 24 characters rather than 30 and the alphabet leaves out
 * 0, 1, 8 and 9, so nobody has to tell a zero from the letter O.
 *
 * `Str::random()` is deliberately not used, for decision 0020's reason: it
 * yields letters and digits rather than random bytes.
 *
 * ## The selector and the verifier
 *
 * The first 8 characters are a **selector** and are stored in the clear; the
 * last 16 are a **verifier** and only their hash is stored. The split is what
 * makes an attempt cost one hash comparison instead of one per stored code: the
 * selector finds at most one row, and the verifier is what acceptance depends
 * on. A selector is not a credential, because it cannot be presented on its own.
 *
 * ## Why this class holds a Base32 encoder of its own
 *
 * `OpenTibbStack\Core\Encryption\Totp` already has one and it is private, and it
 * cannot be made public or moved: decision 0020 section 2 puts exactly one class
 * in that namespace, and `skeleton/tests/Isolation/IsolationRegistry.php` carries
 * a witness asserting that `packages/core/src/Encryption` holds nothing but
 * `Totp.php`. So the twelve lines below are duplicated knowingly rather than
 * reached for, and MASTERPLAN's open items record it. The phase that publishes an
 * encoding utility folds the two together.
 *
 * ## Nothing here reaches a log
 *
 * The whole code and the verifier are credentials: never log them, never put
 * them in an exception message, a URL, a cache key, a queue payload or a
 * committed fixture (AGENTS.md rule 11). Nothing in this class throws, and
 * nothing in it builds a message.
 *
 * Internal (decision 0014 section 3). What crosses the published boundary is a
 * list of formatted strings, from
 * `OpenTibbStack\Core\Contracts\VerifiesRecoveryCodes::createCodes()`.
 */
final readonly class RecoveryCode
{
    /**
     * How many bytes of entropy one code carries.
     *
     * 15, because 15 bytes is 120 bits and Base32 packs five bits per character:
     * 24 characters exactly, with no padding.
     */
    public const int BYTES = 15;

    /**
     * How long a code is, in characters.
     */
    public const int LENGTH = 24;

    /**
     * How many leading characters are the plain selector.
     */
    public const int SELECTOR_LENGTH = 8;

    /**
     * How many characters are shown per group.
     *
     * Six groups of four, which is how a person reads 24 characters off a screen
     * without losing their place.
     */
    public const int GROUP_LENGTH = 4;

    /**
     * How many codes make one set.
     */
    public const int SET_SIZE = 10;

    /**
     * The RFC 4648 Base32 alphabet, which is the one `Encryption\Totp` uses.
     */
    public const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /**
     * @param  string  $selector  The first {@see SELECTOR_LENGTH} characters, or
     *                            an empty string when the value was not a code.
     * @param  string  $verifier  The remaining characters, or an empty string on
     *                            the same terms.
     */
    private function __construct(
        public string $selector,
        #[SensitiveParameter] public string $verifier,
    ) {}

    /**
     * A fresh code.
     *
     * `random_bytes` is the CSPRNG. The banned generators are `rand()`,
     * `mt_rand()` and `uniqid()` (`skeleton/phpstan-disallowed.neon`).
     */
    public static function fresh(): self
    {
        return self::split(self::encode(random_bytes(self::BYTES)));
    }

    /**
     * A submitted value read back as a code, or as two empty strings.
     *
     * ASCII spaces and hyphens are stripped, because a code is shown in six
     * groups of four and a person types or pastes what they see; lower case is
     * folded up, because the alphabet is upper case and nothing is gained by
     * refusing somebody's keyboard. Nothing else is accepted: anything that is
     * not then exactly {@see LENGTH} characters of {@see ALPHABET} yields an
     * empty selector **and** an empty verifier.
     *
     * Both empty rather than a random placeholder, so that the caller's single
     * hash comparison still runs and cannot accidentally match — the shape
     * {@see VerifyTotp::digits()} uses for a submitted code that is not six
     * digits.
     */
    public static function submitted(#[SensitiveParameter] string $value): self
    {
        $stripped = strtoupper(str_replace([' ', '-'], '', $value));

        if (strlen($stripped) !== self::LENGTH) {
            return new self('', '');
        }

        // strspn over the alphabet, not a regular expression: the comparison is
        // over a fixed-length ASCII string and this is what Totp's own decoder
        // checks with.
        return strspn($stripped, self::ALPHABET) === self::LENGTH
            ? self::split($stripped)
            : new self('', '');
    }

    /**
     * Whether this value is a code at all.
     *
     * @phpstan-assert-if-true non-empty-string $this->selector
     * @phpstan-assert-if-true non-empty-string $this->verifier
     */
    public function isWellFormed(): bool
    {
        return $this->selector !== '' && $this->verifier !== '';
    }

    /**
     * The whole code, as it is stored nowhere and shown once.
     */
    public function value(): string
    {
        return $this->selector.$this->verifier;
    }

    /**
     * The whole code in six groups of four, which is how it is shown.
     *
     * Formatting, done here rather than in the controller, because the groups are
     * also what {@see submitted()} strips back out and the two have to agree.
     */
    public function formatted(): string
    {
        return implode(' ', str_split($this->value(), self::GROUP_LENGTH));
    }

    /**
     * Split a well-formed 24-character code into its two halves.
     */
    private static function split(#[SensitiveParameter] string $code): self
    {
        return new self(
            substr($code, 0, self::SELECTOR_LENGTH),
            substr($code, self::SELECTOR_LENGTH),
        );
    }

    /**
     * Base32 encode, RFC 4648, no padding.
     *
     * The same twelve lines `Encryption\Totp` keeps private; see the class
     * docblock for why they are here as well. With {@see BYTES} bytes in, the
     * bit accumulator empties exactly, so the trailing partial group this would
     * otherwise emit never arises — it is written anyway, because a function that
     * is correct only for one input length is a trap for the next caller.
     */
    private static function encode(#[SensitiveParameter] string $bytes): string
    {
        $encoded = '';
        $buffer = 0;
        $bits = 0;

        foreach (str_split($bytes) as $byte) {
            $buffer = ($buffer << 8) | ord($byte);
            $bits += 8;

            while ($bits >= 5) {
                $bits -= 5;
                $encoded .= self::ALPHABET[($buffer >> $bits) & 31];
            }
        }

        if ($bits > 0) {
            $encoded .= self::ALPHABET[($buffer << (5 - $bits)) & 31];
        }

        return $encoded;
    }
}
