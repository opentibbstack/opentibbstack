<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Enums;

/**
 * Why a candidate subdomain was refused (Phase 1 deliverable 3, task T4).
 *
 * One case per rule in OpenTibbStack\Core\Tenancy\SubdomainRules, and the rules
 * are checked in the order the cases are listed here, so the case a caller gets
 * back names the most specific cause rather than the first rule that happens to
 * notice. It appears on the ChecksSubdomain contract and on the SubdomainRefused
 * exception, so it is published surface (decision 0014 section 2).
 *
 * The backed values are stable identifiers for a refusal, not storage: no column
 * holds one. They are what a console command, a log line or a test asserts on,
 * which is why they are strings rather than positions in a list.
 *
 * reason() is a fixed English sentence per case and is the only place refusal
 * wording lives, so the neutral not-found page (task T5) and the creation
 * command (task T6) explain the same rule in the same words. A sentence here
 * never interpolates the candidate: a refusal reason reaches logs, error pages
 * and bug reports, and the candidate is untrusted input (AGENTS.md rule 11).
 * The candidate is available, sanitised, from SubdomainRefused.
 */
enum SubdomainRefusal: string
{
    case Empty = 'empty';

    case Whitespace = 'whitespace';

    case NotLowercase = 'not-lowercase';

    case IllegalCharacter = 'illegal-character';

    case TooLong = 'too-long';

    case HyphenAtEdge = 'hyphen-at-edge';

    case PunycodeLabel = 'punycode-label';

    case ConsecutiveHyphens = 'consecutive-hyphens';

    case Reserved = 'reserved';

    /**
     * The rule, in one sentence, with no part of the candidate in it.
     */
    public function reason(): string
    {
        return match ($this) {
            self::Empty => 'A subdomain is required.',
            self::Whitespace => 'A subdomain holds no whitespace, at either end or inside it. '
                .'Nothing is trimmed for you: the stored value is the value that appears in every URL.',
            self::NotLowercase => 'A subdomain is lowercase. Nothing is lowercased for you, for the same '
                .'reason nothing is trimmed.',
            self::IllegalCharacter => 'A subdomain holds only the letters a to z, the digits 0 to 9 and the '
                .'hyphen. It is one DNS label, so a dot, an underscore and any accented or non-Latin '
                .'character are refused.',
            self::TooLong => 'A subdomain is at most 63 characters, which is the longest a DNS label can be.',
            self::HyphenAtEdge => 'A subdomain does not start or end with a hyphen.',
            self::PunycodeLabel => 'A subdomain does not start with [xn--]. That prefix encodes an '
                .'internationalised name, which can be made to look like another practice. Choose a name '
                .'written in a to z, 0 to 9 and the hyphen.',
            self::ConsecutiveHyphens => 'A subdomain has no two hyphens in a row.',
            self::Reserved => 'That subdomain is reserved for the platform, for mail and name service, or '
                .'for a host that must not be mistaken for one of ours. Choose another.',
        };
    }
}
