<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Exceptions;

use OpenTibbStack\Core\Enums\PermissionNameRefusal;
use RuntimeException;

/**
 * Thrown when a permission name, or a provider's owner, is refused (Phase 2
 * deliverable 9, task T3).
 *
 * The message is the refusal reason, with one constant clause in front of it
 * saying which of the two was refused. It carries no part of the candidate: an
 * exception message reaches logs, error pages and bug reports, and a candidate
 * reaching this class has already failed the grammar, so nothing is known about
 * its bytes (AGENTS.md rule 11). A module's own source is the ordinary case, but
 * a manifest, a route attribute or a scaffolding argument is not, and this class
 * cannot tell which it was handed.
 *
 * The candidate is available through sanitizedName(), inert by construction, for
 * a caller that has to show a module author what was rejected. This mirrors
 * `SubdomainRefused::sanitizedCandidate()`: the safe rendering is a method a
 * caller asks for, never something interpolated into the message.
 *
 * Published surface: a module author catches this (decision 0014 section 2).
 */
final class PermissionNameRefused extends RuntimeException
{
    /**
     * How much of the candidate sanitizedName() keeps, before the cut marker.
     *
     * The longest legal name is 120 bytes (`Permission::MAX_LENGTH`), so a name
     * refused only for its length still comes back whole enough to recognise.
     */
    private const int KEPT = 120;

    /**
     * The cut marker, shown when the candidate was longer than KEPT.
     *
     * Built from the same characters a sanitised candidate is built from, so
     * that the one promise sanitizedName() makes — nothing outside
     * [a-z0-9.?-] comes back — holds for the marker as well.
     */
    private const string CUT = '-x-';

    private function __construct(
        string $message,
        public readonly PermissionNameRefusal $refusal,
        private readonly string $sanitizedName,
    ) {
        parent::__construct($message);
    }

    /**
     * A permission name was refused.
     *
     * @param  string  $name  Possibly untrusted input. It is sanitised here and
     *                        the raw value is not kept on the exception, so that
     *                        no later caller can reach it by accident.
     */
    public static function name(PermissionNameRefusal $refusal, string $name): self
    {
        return new self($refusal->reason(), $refusal, self::sanitize($name));
    }

    /**
     * A provider's owner was refused.
     *
     * The clause is constant text. It is needed because the same grammar serves
     * both, and "exactly three segments" read against an owner would send a
     * module author looking for two dots to add.
     *
     * @param  string  $owner  Possibly untrusted input, as above.
     */
    public static function owner(PermissionNameRefusal $refusal, string $owner): self
    {
        return new self(
            'A provider owner is one segment of a permission name. '.$refusal->reason(),
            $refusal,
            self::sanitize($owner),
        );
    }

    /**
     * The candidate with every byte outside [a-z0-9.-] replaced by a question
     * mark, cut to at most 123 bytes.
     *
     * Safe to put in front of a person: no markup, no control character, no
     * newline, no non-ASCII byte and no unbounded length survive.
     */
    public function sanitizedName(): string
    {
        return $this->sanitizedName;
    }

    private static function sanitize(string $name): string
    {
        // Byte-wise on purpose: no /u modifier, so one unexpected byte becomes
        // one question mark and an invalid UTF-8 sequence cannot make the
        // replacement fail and hand back null.
        $safe = (string) preg_replace('/[^a-z0-9.-]/', '?', $name);

        if (strlen($safe) <= self::KEPT) {
            return $safe;
        }

        return substr($safe, 0, self::KEPT).self::CUT;
    }
}
