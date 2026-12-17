<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Enums;

/**
 * Why a permission name, or a provider's owner, was refused (Phase 2
 * deliverable 9, task T3).
 *
 * One case per rule in `OpenTibbStack\Core\Contracts\Permission`, and the rules
 * are checked in the order the cases are listed here, so the case a caller gets
 * back names the most specific cause rather than the first rule that happens to
 * notice. It appears on the `PermissionNameRefused` exception, so it is
 * published surface (decision 0014 section 2).
 *
 * The backed values are stable identifiers for a refusal, not storage: no column
 * holds one. They are what a test asserts on, which is why they are strings
 * rather than positions in a list.
 *
 * ## One vocabulary for a whole name and for one segment
 *
 * A permission name is `owner.resource.action`; a provider's owner is one
 * segment of the same alphabet. Both are checked against these cases, and
 * `WrongSegmentCount` therefore reads "exactly three" for a name and "exactly
 * one" for an owner. Which of the two was refused is said by the exception's
 * factory, in constant text, not by a separate set of cases: two parallel
 * vocabularies for one grammar is how the two drift apart.
 *
 * reason() is a fixed English sentence per case and is the only place refusal
 * wording lives. A sentence here never interpolates the candidate: a refusal
 * reason reaches logs, error pages and bug reports (AGENTS.md rule 11). The
 * candidate is available, sanitised, from `PermissionNameRefused`.
 */
enum PermissionNameRefusal: string
{
    case Empty = 'empty';

    case Whitespace = 'whitespace';

    case NotLowercase = 'not-lowercase';

    case IllegalCharacter = 'illegal-character';

    case TooLong = 'too-long';

    case WrongSegmentCount = 'wrong-segment-count';

    case EmptySegment = 'empty-segment';

    case SegmentTooLong = 'segment-too-long';

    case LeadingDigit = 'leading-digit';

    case HyphenAtEdge = 'hyphen-at-edge';

    case ConsecutiveHyphens = 'consecutive-hyphens';

    /**
     * The rule, in one sentence, with no part of the candidate in it.
     */
    public function reason(): string
    {
        return match ($this) {
            self::Empty => 'A permission name is required.',
            self::Whitespace => 'A permission name holds no whitespace, at either end or inside it. '
                .'Nothing is trimmed for you: the name is a constant in code, and a stored grant, a route '
                .'attribute and a log line all have to agree on it exactly.',
            self::NotLowercase => 'A permission name is lowercase. Nothing is lowercased for you, for the same '
                .'reason nothing is trimmed.',
            self::IllegalCharacter => 'A permission name holds only the letters a to z, the digits 0 to 9, the '
                .'hyphen and the dot that separates its segments. An underscore, an accented or non-Latin '
                .'character and any punctuation other than those are refused.',
            self::TooLong => 'A permission name is at most 120 bytes, and one segment of it at most 40. A name '
                .'longer than the column that stores a grant would be truncated, and two permissions would '
                .'become one.',
            self::WrongSegmentCount => 'A permission name is exactly three segments separated by dots, in the '
                .'form owner.resource.action. A provider owner is exactly one segment of that alphabet, with '
                .'no dot in it.',
            self::EmptySegment => 'Every segment of a permission name holds at least one character. Two dots in '
                .'a row, or a dot at either end, leaves one empty.',
            self::SegmentTooLong => 'One segment of a permission name is at most 40 bytes.',
            self::LeadingDigit => 'Every segment of a permission name starts with a letter a to z.',
            self::HyphenAtEdge => 'No segment of a permission name starts or ends with a hyphen.',
            self::ConsecutiveHyphens => 'No segment of a permission name has two hyphens in a row.',
        };
    }
}
