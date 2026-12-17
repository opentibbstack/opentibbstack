<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Contracts;

use InvalidArgumentException;
use OpenTibbStack\Core\Enums\PermissionNameRefusal;
use OpenTibbStack\Core\Exceptions\PermissionNameRefused;

/**
 * One permission, declared in code (Phase 2 deliverable 9, task T3).
 *
 * Decision 0018 builds the permission registry in core with no package, and the
 * accepted proposal behind it states why the registry is code and not rows:
 * "With a code registry, the set of permissions is a property of the installed
 * code, identical in every tenant, reviewable in a diff and checkable by CI".
 * A permission therefore exists because this class was constructed in a
 * `ProvidesPermissions` implementation, never because a row was inserted.
 *
 * ## The name
 *
 * Exactly three segments, `owner.resource.action`:
 *
 *     core.roles.manage
 *     patient-index.patients.export
 *
 * The owner segment is what makes a module collision impossible without core
 * knowing the module list: `patient-index.*` cannot collide with `core.*`, and
 * Phase 6's per-tenant enable and disable filters by that segment. It is
 * enforced rather than conventional — `PermissionCatalogue` refuses a permission
 * whose first segment is not its provider's owner() — so the segment can be
 * trusted to say who owns the name.
 *
 * The arity is fixed at three rather than "two or more". A variable-arity name
 * makes group() ambiguous and lets two authors spell one concept at two depths.
 *
 * Lowercase kebab, no underscore and no space, for the reason `AccountType`
 * hyphenates its values: a name ends up in a log line, a route attribute, a
 * cache-key fragment, a JSON key, a console argument and a tenant row, and a
 * space in one of those is a quoting bug waiting to happen. Every check runs on
 * bytes — no /u modifier, strlen() rather than mb_strlen() — so the 120 here is
 * the same 120 as the column that will store a grant, with no encoding in
 * between to disagree about.
 *
 * ## Name and description, and deliberately nothing else
 *
 * No sensitivity marker: re-authentication for sensitive actions is Phase 2
 * deliverable 13, a different task. No field-level marker: field-level deny is
 * Phase 4 deliverable 8, which MASTERPLAN puts out of scope for Phase 2 and
 * which decision 0018 builds "inside the same role model and the same cached
 * resolution, not beside it". Either can be added later as an optional promoted
 * parameter without breaking a caller.
 *
 * ## One copy of the grammar, and why it lives here
 *
 * Validation is in this constructor and nowhere else, the discipline
 * `EmailAddress` sets: two copies of a rule that disagree is the failure found
 * late. It lives in `Core\Contracts` rather than in a tidier internal helper
 * because decision 0014 section 4 lets `CorePublic` depend on nothing but the
 * model layers, so a published class cannot reach an internal one. A module
 * declaring a permission has to reach the grammar, so the grammar is published.
 *
 * Published surface: a module names this class to declare a permission
 * (decision 0014 section 2). Its signature is versioned from here
 * (`AGENTS.md` section 10).
 */
final readonly class Permission
{
    /**
     * The longest a whole name may be, in bytes.
     *
     * Binding rather than decorative: three maximum-length segments and two dots
     * would be 122, so a name made of long segments is refused by this before it
     * is refused by MAX_SEGMENT_LENGTH.
     */
    public const int MAX_LENGTH = 120;

    /**
     * The longest one segment may be, in bytes.
     */
    public const int MAX_SEGMENT_LENGTH = 40;

    /**
     * How many segments a name has. Exactly, not at least.
     */
    public const int SEGMENTS = 3;

    private function __construct(
        public string $name,
        public string $description,
    ) {}

    /**
     * Declare a permission, or refuse it.
     *
     * @param  string  $name  `owner.resource.action`, as above.
     * @param  string  $description  One line of English, for the role screen
     *                               (Phase 5 deliverable 6). A code constant,
     *                               never a value from a request.
     *
     * @throws PermissionNameRefused when the name does not match the grammar.
     * @throws InvalidArgumentException when the description is empty or is more
     *                                  than one line. Not a published refusal:
     *                                  a description comes from the same source
     *                                  file as the name and a missing one is a
     *                                  programming error, not input.
     */
    public static function named(string $name, string $description): self
    {
        $refusal = self::refusalFor($name, self::SEGMENTS);

        if ($refusal !== null) {
            throw PermissionNameRefused::name($refusal, $name);
        }

        if (trim($description) === '') {
            throw new InvalidArgumentException('A permission description is required.');
        }

        if (preg_match('/[\r\n]/', $description) === 1) {
            throw new InvalidArgumentException('A permission description is one line.');
        }

        return new self($name, $description);
    }

    /**
     * Accept a provider's owner, or throw.
     *
     * One segment of the same alphabet, checked by the same rules, so an owner
     * and the first segment of a name can never be legal in different shapes.
     * Called by `PermissionCatalogue` on registration; a provider does not have
     * to call it itself.
     *
     * @throws PermissionNameRefused when the owner does not match the grammar.
     */
    public static function assertOwner(string $owner): void
    {
        $refusal = self::refusalFor($owner, 1);

        if ($refusal !== null) {
            throw PermissionNameRefused::owner($refusal, $owner);
        }
    }

    /**
     * Who owns this permission: the first segment.
     */
    public function owner(): string
    {
        return explode('.', $this->name)[0];
    }

    /**
     * The group this permission is listed under: the first two segments.
     *
     * Derived rather than declared, so a name cannot claim one group and sit in
     * another, and so there is no second field to keep in sync. `core.roles.view`
     * and `core.roles.manage` are both in `core.roles`.
     */
    public function group(): string
    {
        $segments = explode('.', $this->name);

        return $segments[0].'.'.$segments[1];
    }

    /**
     * Why this candidate may not be used, or null if it may.
     *
     * Order matters only for the message. The first failure wins, and the order
     * names the most specific cause: a padded `" Core.Roles.View "` is reported
     * as whitespace rather than as a capital, because telling an author their
     * name is not lowercase when the real problem is a stray space sends them
     * looking for the wrong thing. The same reading `SubdomainRules` gives.
     *
     * @param  string  $candidate  Possibly untrusted input. It may be empty,
     *                             arbitrarily long and arbitrary bytes.
     * @param  int  $segments  How many segments this candidate must have: three
     *                         for a name, one for an owner.
     */
    private static function refusalFor(string $candidate, int $segments): ?PermissionNameRefusal
    {
        if ($candidate === '') {
            return PermissionNameRefusal::Empty;
        }

        // \s before the character-class check, so padding and an embedded
        // newline are named as what they are rather than as an illegal
        // character. A null byte is not \s and falls through to the class.
        if (preg_match('/\s/', $candidate) === 1) {
            return PermissionNameRefusal::Whitespace;
        }

        if (preg_match('/[A-Z]/', $candidate) === 1) {
            return PermissionNameRefusal::NotLowercase;
        }

        $alphabet = $segments === 1 ? '/\A[a-z0-9-]+\z/D' : '/\A[a-z0-9.-]+\z/D';

        if (preg_match($alphabet, $candidate) !== 1) {
            return PermissionNameRefusal::IllegalCharacter;
        }

        if (strlen($candidate) > self::MAX_LENGTH) {
            return PermissionNameRefusal::TooLong;
        }

        $parts = explode('.', $candidate);

        if (count($parts) !== $segments) {
            return PermissionNameRefusal::WrongSegmentCount;
        }

        foreach ($parts as $part) {
            if ($part === '') {
                return PermissionNameRefusal::EmptySegment;
            }

            if (strlen($part) > self::MAX_SEGMENT_LENGTH) {
                return PermissionNameRefusal::SegmentTooLong;
            }

            // After the alphabet check the first byte is a letter, a digit or a
            // hyphen, so these two cover every way a segment can start wrong.
            if (preg_match('/\A[0-9]/', $part) === 1) {
                return PermissionNameRefusal::LeadingDigit;
            }

            if (str_starts_with($part, '-') || str_ends_with($part, '-')) {
                return PermissionNameRefusal::HyphenAtEdge;
            }

            if (str_contains($part, '--')) {
                return PermissionNameRefusal::ConsecutiveHyphens;
            }
        }

        return null;
    }
}
