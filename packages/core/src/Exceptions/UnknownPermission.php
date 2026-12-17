<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Exceptions;

use RuntimeException;

/**
 * No permission has that name (Phase 2 deliverable 9, task T3).
 *
 * Thrown by `PermissionRegistry::get()`, never by has(). The split is
 * deliberate and it is the fail-closed half of the registry: has() answers false
 * for an unknown name and for a malformed one and never throws, because the gate
 * (task T7) calls it on every request and an exception there invites a catch
 * that swallows into an allow. A caller that asks get() for the object has
 * already decided the name is one its own code ships, so an absent one is a
 * programming error and stops.
 *
 * ## No part of the name in the message
 *
 * Unlike `DuplicatePermission` and `PermissionOwnerMismatch`, whose values have
 * passed the grammar before they are interpolated, the name here is whatever a
 * caller asked for: a route attribute, a manifest entry or a console argument,
 * and therefore possibly untrusted (`AGENTS.md` rule 11). It is available,
 * sanitised, through sanitizedName(), the same shape `SubdomainRefused` uses.
 *
 * Published surface: an application catches this (decision 0014 section 2).
 */
final class UnknownPermission extends RuntimeException
{
    /**
     * How much of the name sanitizedName() keeps, before the cut marker. The
     * longest legal name is 120 bytes (`Permission::MAX_LENGTH`).
     */
    private const int KEPT = 120;

    /**
     * The cut marker, built from the characters a sanitised name is built from.
     */
    private const string CUT = '-x-';

    private function __construct(private readonly string $sanitizedName)
    {
        parent::__construct(
            'No permission has that name. The name is not repeated here, because it may have come from a request; '
            .'it is available, sanitised, from sanitizedName(). The permissions that exist are a property of the '
            .'installed code, not of any tenant\'s database.',
        );
    }

    /**
     * @param  string  $name  Possibly untrusted input. It is sanitised here and
     *                        the raw value is not kept on the exception.
     */
    public static function named(string $name): self
    {
        return new self(self::sanitize($name));
    }

    /**
     * The name with every byte outside [a-z0-9.-] replaced by a question mark,
     * cut to at most 123 bytes.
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
