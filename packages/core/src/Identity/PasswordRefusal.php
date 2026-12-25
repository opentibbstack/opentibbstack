<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

/**
 * Why a typed password may not be stored (Phase 2 deliverable 3, task T9).
 *
 * One vocabulary for {@see PasswordInput} and the command that reports it, in
 * the shape {@see EmailAddressRefusal} sets for the address beside it.
 *
 * ## This is not the password policy
 *
 * Password **rules** are deliverable 14 (task T18) and the breached-password
 * check is task T19. What is here is the shortest list a first credential can
 * ship with and still be honest: a length floor, and three cases where the
 * stored value would not be the value that was typed. There is no composition
 * rule, no dictionary and no reuse check, because no task has set one and
 * inventing one would be inventing a requirement (AGENTS.md rule 3).
 *
 * Internal (decision 0014 sections 2 and 3): {@see PasswordInput} and
 * `OpenTibbStack\Core\Console\SetIdentityPasswordCommand` name it, both
 * `CoreInternal`, and nothing outside core can reach either.
 */
enum PasswordRefusal: string
{
    /**
     * Nothing was typed.
     *
     * Not "only whitespace": a password is never trimmed, so a value of four
     * spaces is four characters and is refused by the length floor instead.
     * Trimming would store something other than what was typed, and the person
     * would then be unable to sign in with what they chose.
     */
    case Blank = 'blank';

    /**
     * The value is not valid UTF-8.
     *
     * Refused rather than stored: bcrypt would hash the bytes happily, but the
     * value cannot be rendered, compared or retyped reliably, and a terminal or
     * a browser that re-encodes it on the way in produces a different password
     * next time.
     */
    case Encoding = 'encoding';

    /**
     * The value holds a NUL byte.
     *
     * Refused here rather than left to the hasher, which is where this would
     * otherwise be discovered: `BcryptHasher::make()` wraps `password_hash()`
     * in `catch (Error)` and rethrows every `Error` — a `ValueError` included —
     * as `RuntimeException('Bcrypt hashing not supported.')`, which is a
     * sentence that sends an operator to look for a broken PHP build rather than
     * at what they pasted. `NulByteHashingTest` records what PHP really does
     * with one.
     */
    case Nul = 'nul';

    /**
     * Shorter than the floor.
     */
    case TooShort = 'too_short';

    /**
     * Longer than bcrypt compares.
     *
     * This is the one refusal that exists because of the algorithm rather than
     * the person: bcrypt reads the first 72 bytes and ignores the rest, so a
     * longer passphrase is silently shortened. Laravel can refuse it —
     * `BcryptHasher` checks `hashing.bcrypt.limit` — but that option defaults to
     * null and the skeleton ships no `config/hashing.php`, so nothing would
     * refuse it. Measured in bytes, not characters, because that is what bcrypt
     * counts: a 72-character passphrase of accented letters is more than 72
     * bytes.
     */
    case TooLong = 'too_long';
}
