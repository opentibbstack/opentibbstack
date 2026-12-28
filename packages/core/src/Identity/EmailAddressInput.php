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
 * Whether an email address typed by a person may be stored, and what it folds to
 * (AGENTS.md rule 22, Phase 2 task T2a).
 *
 * {@see EmailAddress} normalises and deliberately does not validate: "A function
 * that both folded and validated would have to throw, and every lookup would
 * then need to handle a throw for input that simply does not match any account."
 * This is the other half — the edge check that task T2a owes, in the one place
 * the write path and (task T2b) the membership command's lookup prompt can both
 * reach.
 *
 * ## A pure function, and no I/O
 *
 * Nothing here reads a database, a configuration value, a clock or a log. It
 * takes a string and returns this object. That is what lets it be called twice —
 * once before a write, once before a lookup — and be the same answer both times,
 * and it is why its unit test needs no database.
 *
 * ## The order of the checks is load bearing
 *
 * Each check exists because the one after it cannot be trusted until it has run:
 *
 *  1. **Encoding, before anything multibyte.** `mb_strtolower()` on invalid
 *     UTF-8 substitutes bytes rather than failing, so normalising first would
 *     silently store something the operator never typed — and under a unique
 *     index, two mangled addresses can fold onto one another.
 *  2. **Whitespace and control characters, before normalising.**
 *     `EmailAddress::normalise()` calls `trim()`, which strips
 *     `" \t\n\r\0\x0B"` and nothing else: U+00A0, U+2007, U+202F and U+3000 all
 *     survive it and all are invisible in a terminal. A leading U+00A0 would
 *     otherwise store a second account for one person, under an index that
 *     cannot see the difference. Surrounding ASCII whitespace is trimmed rather
 *     than refused, because that is what a paste into a terminal looks like; any
 *     other whitespace, anywhere, is refused, because an address has none.
 *  3. **Length, after normalising.** Lowercasing can change the character count
 *     — U+0130 folds to two characters — so the count that matters is the one
 *     the column will hold. 254 is `identities.email` and RFC 5321's limit on a
 *     forward path.
 *  4. **Shape, last.** `FILTER_VALIDATE_EMAIL`, which is what Laravel's own
 *     `email` rule defaults to. No new dependency and no pattern of our own.
 *
 * ## What `FILTER_VALIDATE_EMAIL` refuses, accepted for Phase 2
 *
 * It refuses a non-ASCII address: an internationalised local part
 * (`müller@example.test`) and an internationalised domain in its Unicode form
 * are both rejected, because the filter implements RFC 822 as amended and knows
 * nothing of SMTPUTF8 or punycode. **OTS accepts that limit for Phase 2 and
 * says so rather than discovering it later**: a practice whose staff hold such
 * addresses cannot be given accounts under their real address yet.
 * `IdentityEmailInputTest` pins the refusal so the limit is a recorded decision
 * rather than a surprise, and `skeleton/README.md` records it for an operator.
 * Lifting it means either punycode conversion of the domain or a validator of
 * our own, and both are a decision about what the Phase 3 keyed hash folds —
 * which is decision 0017's territory, not this task's.
 *
 * ## Never log the value
 *
 * The argument and {@see $address} are an email address, classified
 * `encrypted + searchable` (decision 0017). Treat both as encrypted data: never
 * log them, never put either in an exception message, a URL, a cache key, a
 * queue payload or a committed test fixture (AGENTS.md rule 11). That is why a
 * refusal is an enum case and a character count, and never the value: a caller
 * turning a refusal into a sentence has nothing to quote back.
 *
 * Internal (decision 0014 section 3), and so is {@see EmailAddressRefusal},
 * which it returns: a refusal is read by the console command that prints it and
 * by nothing outside core.
 */
final readonly class EmailAddressInput
{
    /**
     * Characters the normalised address may not contain, anywhere.
     *
     * `\p{Z}` is every Unicode separator, which is the ASCII space, U+00A0 and
     * the typographic spaces; `\p{C}` is every control, format and unassigned
     * character, which is where a zero-width space and a bidirectional override
     * live. Anchoring is not wanted here: the match is "does it hold one at
     * all", not "is it one".
     */
    private const string FORBIDDEN_PATTERN = '/[\p{Z}\p{C}]/u';

    /**
     * The longest address that is stored, in characters.
     *
     * Matches the `email` column in the identities migration, which is RFC
     * 5321's limit on a forward path.
     */
    public const int MAX_LENGTH = 254;

    /**
     * @param  string|null  $address  The normalised address, or null when it was
     *                                refused.
     * @param  EmailAddressRefusal|null  $refusal  Why it was refused, or null
     *                                             when it was accepted.
     * @param  int  $length  The normalised length in characters, which is the
     *                       one measurement a caller may report back to a
     *                       person. Zero when the encoding check refused the
     *                       value, because counting characters in invalid UTF-8
     *                       is not a measurement.
     */
    private function __construct(
        #[SensitiveParameter] public ?string $address,
        public ?EmailAddressRefusal $refusal,
        public int $length,
    ) {}

    /**
     * Check one typed address, and fold it if it passes.
     */
    public static function of(#[SensitiveParameter] string $email): self
    {
        // trim() is byte-safe and runs before the encoding check on purpose: it
        // cannot corrupt invalid UTF-8 and it is what decides "nothing was
        // typed" for a value that is only spaces.
        $trimmed = trim($email);

        if ($trimmed === '') {
            return self::refused(EmailAddressRefusal::Blank, 0);
        }

        if (! mb_check_encoding($trimmed, 'UTF-8')) {
            return self::refused(EmailAddressRefusal::Encoding, 0);
        }

        if (preg_match(self::FORBIDDEN_PATTERN, $trimmed) === 1) {
            return self::refused(EmailAddressRefusal::Whitespace, mb_strlen($trimmed, 'UTF-8'));
        }

        // The one normalisation, so that what is stored and what is looked up
        // are folded by the same function (decision 0017).
        $normalised = EmailAddress::normalise($trimmed);

        $length = mb_strlen($normalised, 'UTF-8');

        if ($length > self::MAX_LENGTH) {
            return self::refused(EmailAddressRefusal::TooLong, $length);
        }

        if (filter_var($normalised, FILTER_VALIDATE_EMAIL) === false) {
            return self::refused(EmailAddressRefusal::Shape, $length);
        }

        return new self($normalised, null, $length);
    }

    /**
     * Whether this address may be stored.
     *
     * A method rather than a caller comparing `$address` to null, so that
     * PHPStan narrows `$address` to a string for the caller that asks.
     *
     * @phpstan-assert-if-true non-empty-string $this->address
     * @phpstan-assert-if-true null $this->refusal
     */
    public function isAcceptable(): bool
    {
        return $this->address !== null && $this->address !== '';
    }

    private static function refused(EmailAddressRefusal $refusal, int $length): self
    {
        return new self(null, $refusal, $length);
    }
}
