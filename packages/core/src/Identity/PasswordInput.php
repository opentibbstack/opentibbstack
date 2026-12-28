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
 * One typed password, checked before it is hashed (Phase 2 deliverable 3,
 * task T9).
 *
 * The shape {@see EmailAddressInput} sets for the address beside it: a value
 * object that either carries the value or carries a reason, so a caller cannot
 * use an unchecked one by forgetting to ask.
 *
 * ## It never changes the value
 *
 * No trim, no normalisation, no case folding. What is typed is what is hashed.
 * The address beside it is folded on purpose, because a lookup has to find it
 * again; a password is only ever compared against its own hash, and folding one
 * would mean storing something the person did not choose and cannot retype.
 *
 * ## The order of the checks
 *
 * Blank, then encoding, then NUL, then the two lengths — each check protects the
 * one after it. `mb_strlen()` on invalid UTF-8 is not a measurement, and a NUL
 * byte makes the hasher throw an exception that names the wrong problem
 * ({@see PasswordRefusal::Nul}), so both are settled before anything is counted.
 *
 * ## What is a measurement and what is not
 *
 * {@see $characters} and {@see $bytes} are the only two things a caller may
 * report back to a person, which is what the length refusals need. The value
 * itself is never reported, never logged, never put in an exception message and
 * never written to an audit entry (AGENTS.md rule 11) — a password is not
 * personal data in decision 0005's sense, it is a credential, which is stricter.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class PasswordInput
{
    /**
     * The shortest password that may be stored, in characters.
     *
     * A floor and nothing more. Password rules are deliverable 14 (task T18):
     * composition, a breach check (task T19) and a reuse rule all belong there,
     * and this value moves there with them if that task decides differently.
     */
    public const int MIN_CHARACTERS = 12;

    /**
     * The longest password bcrypt compares, in bytes.
     *
     * See {@see PasswordRefusal::TooLong}: bcrypt reads 72 bytes and ignores
     * the rest, so anything longer is a password whose tail does nothing.
     */
    public const int MAX_BYTES = 72;

    /**
     * @param  string|null  $password  The value, exactly as typed, or null when
     *                                 it was refused.
     * @param  PasswordRefusal|null  $refusal  Why it was refused, or null when
     *                                         it was accepted.
     * @param  int  $characters  The length in characters, or zero when the
     *                           encoding check refused the value, because
     *                           counting characters in invalid UTF-8 is not a
     *                           measurement.
     * @param  int  $bytes  The length in bytes, which is always countable.
     */
    private function __construct(
        #[SensitiveParameter] public ?string $password,
        public ?PasswordRefusal $refusal,
        public int $characters,
        public int $bytes,
    ) {}

    /**
     * Check one typed password.
     */
    public static function of(#[SensitiveParameter] string $password): self
    {
        $bytes = strlen($password);

        if ($password === '') {
            return self::refused(PasswordRefusal::Blank, 0, 0);
        }

        if (! mb_check_encoding($password, 'UTF-8')) {
            return self::refused(PasswordRefusal::Encoding, 0, $bytes);
        }

        if (str_contains($password, "\0")) {
            return self::refused(PasswordRefusal::Nul, mb_strlen($password, 'UTF-8'), $bytes);
        }

        $characters = mb_strlen($password, 'UTF-8');

        if ($characters < self::MIN_CHARACTERS) {
            return self::refused(PasswordRefusal::TooShort, $characters, $bytes);
        }

        if ($bytes > self::MAX_BYTES) {
            return self::refused(PasswordRefusal::TooLong, $characters, $bytes);
        }

        return new self($password, null, $characters, $bytes);
    }

    /**
     * Whether this password may be stored.
     *
     * A method rather than a caller comparing `$password` to null, so that
     * PHPStan narrows `$password` to a string for the caller that asks — the
     * shape {@see EmailAddressInput::isAcceptable()} uses.
     *
     * @phpstan-assert-if-true non-empty-string $this->password
     * @phpstan-assert-if-true null $this->refusal
     */
    public function isAcceptable(): bool
    {
        return $this->password !== null && $this->password !== '';
    }

    private static function refused(PasswordRefusal $refusal, int $characters, int $bytes): self
    {
        return new self(null, $refusal, $characters, $bytes);
    }
}
