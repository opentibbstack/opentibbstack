<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Exceptions;

use OpenTibbStack\Core\Enums\SubdomainRefusal;
use RuntimeException;

/**
 * Thrown when a candidate subdomain is refused (Phase 1 deliverable 3, task
 * T4).
 *
 * The message is the refusal reason and nothing else. It carries no part of the
 * candidate, because an exception message reaches logs, error pages and bug
 * reports, and the candidate is untrusted input: a host header or a console
 * argument can hold markup, control characters, a newline that would forge a
 * second log line, or kilobytes of padding (AGENTS.md rule 11).
 *
 * The candidate is available through sanitizedCandidate(), inert by
 * construction, for a caller that has to show the operator what was rejected.
 * This mirrors StatementRefused::sanitizedStatement(): the safe rendering is a
 * method a caller asks for, never something interpolated into the message.
 *
 * Published surface: application code catches this (decision 0014 section 2).
 */
final class SubdomainRefused extends RuntimeException
{
    /**
     * How much of the candidate sanitizedCandidate() keeps, before the cut
     * marker. One DNS label's worth plus one character, so that a candidate
     * refused only for its length still comes back whole enough to recognise.
     */
    private const int KEPT = 64;

    /**
     * The cut marker, shown when the candidate was longer than KEPT.
     *
     * Built from the same characters a sanitised candidate is built from, so
     * that the one promise sanitizedCandidate() makes — nothing outside
     * [a-z0-9?-] comes back — holds for the marker as well. A caller that
     * escapes the value for one context does not have to think about a second
     * character class for the marker.
     */
    private const string CUT = '-x-';

    private function __construct(
        public readonly SubdomainRefusal $refusal,
        private readonly string $sanitizedCandidate,
    ) {
        parent::__construct($refusal->reason());
    }

    /**
     * @param  string  $candidate  Untrusted input. It is sanitised here and the
     *                             raw value is not kept on the exception, so
     *                             that no later caller can reach it by
     *                             accident.
     */
    public static function because(SubdomainRefusal $refusal, string $candidate): self
    {
        return new self($refusal, self::sanitize($candidate));
    }

    /**
     * The candidate with every byte outside [a-z0-9-] replaced by a question
     * mark, cut to at most 67 characters.
     *
     * Safe to put in front of a person: no markup, no control character, no
     * newline, no non-ASCII byte and no unbounded length survive. It is still
     * the shape of something a stranger sent, so it belongs in a console reply
     * to the operator who typed it, not in a log line.
     */
    public function sanitizedCandidate(): string
    {
        return $this->sanitizedCandidate;
    }

    private static function sanitize(string $candidate): string
    {
        // Byte-wise on purpose: no /u modifier, so one unexpected byte becomes
        // one question mark and an invalid UTF-8 sequence cannot make the
        // replacement fail and hand back null.
        $safe = (string) preg_replace('/[^a-z0-9-]/', '?', $candidate);

        if (strlen($safe) <= self::KEPT) {
            return $safe;
        }

        return substr($safe, 0, self::KEPT).self::CUT;
    }
}
