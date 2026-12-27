<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use OpenTibbStack\Core\Encryption\Totp;
use SensitiveParameter;

/**
 * One handoff token, and the browser handle it is bound to (Phase 2 deliverable
 * 3, decision 0024 section 1, task T10).
 *
 * ## Hexadecimal, not Base32
 *
 * 30 bytes from `random_bytes()`, hex encoded by `bin2hex()`: 60 characters, 240
 * bits. Base32 was the plan and is not what shipped, and the reason is the house
 * habit rather than taste. Base32 exists in OTS for values **a person reads off a
 * screen** — the TOTP secret ({@see Totp}) and a
 * recovery code ({@see RecoveryCode}) — because its alphabet leaves out 0, 1, 8
 * and 9 so nobody has to tell a zero from the letter O. Nobody ever sees a
 * handoff token: it is minted by a server, carried in a form body and spent by a
 * server, inside a minute.
 *
 * Every machine-only random value in OTS is already `bin2hex(random_bytes(n))` —
 * `Console\MigrationLock`'s owner token, `Database\TenantDatabaseCredential`'s
 * generated password, `Tenancy\TenantNames`' placeholder — so hex is the
 * consistent choice here and Base32 would have been the odd one. It also avoids
 * a **third** copy of the twelve-line Base32 encoder: `Encryption\Totp`'s is
 * private and cannot be moved (decision 0020 section 2, and the isolation
 * registry's witness that `packages/core/src/Encryption` holds nothing but
 * `Totp.php`), `RecoveryCode` already carries a second copy knowingly, and
 * MASTERPLAN records that duplication as a debt. Adding to it for a value nobody
 * reads would have been paying the cost twice over for none of the benefit.
 *
 * ## The selector and the verifier
 *
 * The first {@see SELECTOR_LENGTH} characters are a **selector** and are stored
 * in the clear; the remaining {@see VERIFIER_LENGTH} are a **verifier** and only
 * their hash is stored. The split is what makes an attempt cost one hash
 * comparison rather than one per live token: the selector finds at most one row,
 * and the verifier is what acceptance depends on. A selector is not a credential,
 * because it cannot be presented on its own — the call decision 0021 section 4
 * made for `credential_id` and decision 0023 section 1 made for a recovery code.
 *
 * The selector is unique **platform-wide**, unlike a recovery code's, which is
 * unique per identity: a recovery code is looked up by `(identity_id, selector)`
 * because the pending session already names the identity, while a handoff token
 * is the thing that names it. 80 bits make a collision a non-event, and a
 * collision is an insert failure answered as the ordinary refusal.
 *
 * ## The handle is a secret while it is live
 *
 * {@see freshHandle()} is 16 bytes, 32 hex characters. It is **not** a handle in
 * the sense a selector is: whoever learns a live handle can bind a token of their
 * own to the browser that holds it, which is the forced-sign-in attack the
 * binding exists to stop. It therefore gets the same treatment as the token —
 * never logged, never in an exception message, never in a cache key, a queue
 * payload or a committed fixture (AGENTS.md rule 11) — and the same lifetime,
 * replaced on every leg 2 and forgotten on every leg 4. It travels in one query
 * string, to one central host, which is the residual decision 0024 section 3
 * states.
 *
 * ## Nothing here reaches a log
 *
 * Nothing in this class throws and nothing in it builds a message.
 *
 * Internal (decision 0014 section 3). What crosses the published boundary is a
 * string, from `Contracts\HandsOffToTenant`.
 */
final readonly class HandoffCode
{
    /**
     * How many bytes of entropy one token carries.
     */
    public const int BYTES = 30;

    /**
     * How long a token is, in characters. Two per byte.
     */
    public const int LENGTH = 60;

    /**
     * How many leading characters are the plain selector: 80 bits.
     */
    public const int SELECTOR_LENGTH = 20;

    /**
     * How many trailing characters are the hashed verifier: 160 bits.
     */
    public const int VERIFIER_LENGTH = self::LENGTH - self::SELECTOR_LENGTH;

    /**
     * How many bytes of entropy one browser handle carries.
     */
    public const int HANDLE_BYTES = 16;

    /**
     * How long a browser handle is, in characters.
     */
    public const int HANDLE_LENGTH = 32;

    /**
     * The alphabet `bin2hex()` produces: lower case, nothing else.
     */
    public const string ALPHABET = '0123456789abcdef';

    /**
     * @param  string  $selector  The first {@see SELECTOR_LENGTH} characters, or
     *                            an empty string when the value was not a token.
     * @param  string  $verifier  The remaining characters, or an empty string on
     *                            the same terms.
     */
    private function __construct(
        public string $selector,
        #[SensitiveParameter] public string $verifier,
    ) {}

    /**
     * A fresh token.
     *
     * `random_bytes` is the CSPRNG. The banned generators are `rand()`,
     * `mt_rand()` and `uniqid()` (`skeleton/phpstan-disallowed.neon`).
     */
    public static function fresh(): self
    {
        return self::split(bin2hex(random_bytes(self::BYTES)));
    }

    /**
     * A fresh browser handle.
     *
     * A secret for as long as the token it binds; see the class docblock.
     *
     * @return non-empty-string Always exactly {@see HANDLE_LENGTH} characters:
     *                          `bin2hex()` of {@see HANDLE_BYTES} bytes is two
     *                          characters per byte and never empty.
     */
    public static function freshHandle(): string
    {
        return bin2hex(random_bytes(self::HANDLE_BYTES));
    }

    /**
     * Whether a submitted value is a browser handle at all.
     *
     * Exactly {@see HANDLE_LENGTH} characters of {@see ALPHABET} and nothing
     * else. Nothing is stripped and nothing is folded: a handle is passed from
     * one server to another through a query string and is never typed, so a
     * value that is not already in the one form it is written in is not a handle.
     *
     * `strspn` over the alphabet rather than a regular expression, which is what
     * `RecoveryCode::submitted()` and `Encryption\Totp`'s decoder both check
     * with.
     *
     * @phpstan-assert-if-true non-empty-string $value
     */
    public static function isHandle(#[SensitiveParameter] string $value): bool
    {
        return strlen($value) === self::HANDLE_LENGTH
            && strspn($value, self::ALPHABET) === self::HANDLE_LENGTH;
    }

    /**
     * A submitted value read back as a token, or as two empty strings.
     *
     * ASCII spaces are stripped and upper case is folded down, because a token
     * crosses a form and a careless template is a likelier source of a stray
     * space than a careless person. Anything that is not then exactly
     * {@see LENGTH} characters of {@see ALPHABET} yields an empty selector **and**
     * an empty verifier.
     *
     * Both empty rather than a random placeholder, so that the caller's single
     * hash comparison still runs and cannot accidentally match — the shape
     * {@see RecoveryCode::submitted()} and {@see VerifyTotp} both use.
     */
    public static function submitted(#[SensitiveParameter] string $value): self
    {
        $stripped = strtolower(str_replace(' ', '', $value));

        if (strlen($stripped) !== self::LENGTH) {
            return new self('', '');
        }

        return strspn($stripped, self::ALPHABET) === self::LENGTH
            ? self::split($stripped)
            : new self('', '');
    }

    /**
     * Whether this value is a token at all.
     *
     * @phpstan-assert-if-true non-empty-string $this->selector
     * @phpstan-assert-if-true non-empty-string $this->verifier
     */
    public function isWellFormed(): bool
    {
        return $this->selector !== '' && $this->verifier !== '';
    }

    /**
     * The whole token, as it is stored nowhere and sent once.
     */
    public function value(): string
    {
        return $this->selector.$this->verifier;
    }

    /**
     * Split a well-formed token into its two halves.
     */
    private static function split(#[SensitiveParameter] string $token): self
    {
        return new self(
            substr($token, 0, self::SELECTOR_LENGTH),
            substr($token, self::SELECTOR_LENGTH),
        );
    }
}
