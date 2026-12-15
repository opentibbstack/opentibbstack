<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

/**
 * Why a typed email address may not be stored (AGENTS.md rule 22, Phase 2
 * task T2a).
 *
 * One vocabulary for the three things that have to agree: the edge check
 * ({@see EmailAddressInput}), the sentence an operator reads, and the tests,
 * which assert the case rather than the wording. A message can be reworded; a
 * case cannot, without changing what the tests mean.
 *
 * Every case means **nothing was written**. None of them carries the address:
 * a refusal is a case and a character count, because the value is classified
 * `encrypted + searchable` (decision 0017) and a refusal message is exactly the
 * kind of place it must not reach (AGENTS.md rule 11).
 *
 * The backed values are not stored in any column today. They are the slugs a
 * caller may put in an audit context or a log line, and they say nothing about
 * the value they refused.
 *
 * ## Internal, and deliberately not in `Core\Enums`
 *
 * This sits beside the code that produces it rather than in the published enum
 * namespace (decision 0014 sections 2 and 3). Only `EmailAddressInput`, which
 * returns it, and `OpenTibbStack\Core\Console\CreateIdentityCommand`, which
 * turns it into a sentence, ever name it — both `CoreInternal`. Publishing it
 * would freeze the set of reasons an address can be refused as versioned
 * surface, and Phase 3 changes what an address has to satisfy when the keyed
 * hash replaces the plaintext index. If an application ever needs to read a
 * refusal, that is a contract to design then, not a namespace to have guessed
 * at now.
 */
enum EmailAddressRefusal: string
{
    /**
     * Nothing was typed, or only ASCII whitespace was.
     */
    case Blank = 'blank';

    /**
     * The bytes are not valid UTF-8.
     *
     * Refused before anything multibyte runs: `mb_strtolower()` substitutes
     * bytes rather than failing, so normalising invalid UTF-8 silently stores an
     * address nobody typed.
     */
    case Encoding = 'encoding';

    /**
     * It holds whitespace or a control character that `trim()` does not strip.
     *
     * U+00A0, U+2007, U+202F, U+3000 and the zero-width characters are all
     * invisible in a terminal and all survive `trim()`, so an address carrying
     * one looks identical to one that does not and stores as a second account
     * for one person.
     */
    case Whitespace = 'whitespace';

    /**
     * It is longer than the column holds, measured after normalisation.
     */
    case TooLong = 'too_long';

    /**
     * It is not the shape of an email address.
     *
     * This is also the case a non-ASCII address lands in: `FILTER_VALIDATE_EMAIL`
     * knows nothing of SMTPUTF8 or punycode, which Phase 2 accepts as a limit.
     * See {@see EmailAddressInput} for what that costs and what lifting it would
     * need.
     */
    case Shape = 'shape';

    /**
     * A one-line explanation, for an operator reading a terminal.
     *
     * Deliberately says nothing about the value: see the enum docblock.
     */
    public function describe(): string
    {
        return match ($this) {
            self::Blank => 'no address was given',
            self::Encoding => 'that address is not valid UTF-8',
            self::Whitespace => 'that address contains whitespace or a control character',
            self::TooLong => 'that address is longer than the column holds',
            self::Shape => 'that address is not the shape of an email address, or is not ASCII',
        };
    }
}
