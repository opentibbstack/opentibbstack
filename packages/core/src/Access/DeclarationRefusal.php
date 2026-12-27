<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Access;

/**
 * Why a route may not be served (Phase 2 deliverable 10, task T7).
 *
 * One case per way a declaration can be wrong, in the shape `SeedingRefusal`
 * and `SubdomainRefusal` already set: the reason is a value, so the same answer
 * is given by the request path and by the check command, and a test can name a
 * cause rather than matching a sentence.
 *
 * Every case is refused identically to a requester — the neutral not-found page
 * — and distinguished only in the log line and in the checker's output, which an
 * operator and a reviewer read and a stranger does not.
 *
 * Internal (decision 0014 section 3): an application never catches a refusal
 * here. A route whose declaration is wrong is a defect in the code that
 * registered it, not a condition to handle at runtime.
 */
enum DeclarationRefusal: string
{
    /**
     * The route declares nothing at all. The deny-by-default case, and the one
     * MASTERPLAN's acceptance check names: "A route with no declared permission
     * is refused, and CI fails if such a route exists."
     */
    case Missing = 'missing';

    /**
     * The route declares more than one of the three. Not "the stricter one
     * wins": a route carrying `ots.public` beside `ots.can:…` reads as locked
     * and would behave as open, and guessing which was meant is how that
     * happens.
     */
    case Several = 'several';

    /**
     * `ots.can` with no permission after the colon. A declaration that names
     * nothing is not a declaration.
     */
    case PermissionNameMissing = 'permission-name-missing';

    /**
     * `ots.can:a,b`. One route, one permission: a combining rule — any of them,
     * or all of them — is a requirement no task has set, and picking one here
     * would decide it silently for every later screen.
     */
    case SeveralPermissionNames = 'several-permission-names';

    /**
     * `ots.can:<name>` naming a permission the installed code does not offer: a
     * typo, a renamed permission, or a module that is not installed. It is
     * refused rather than resolving: a route guarded by a permission nobody can
     * hold is at best unreachable and at worst a guard that silently checks
     * nothing.
     */
    case UnregisteredPermission = 'unregistered-permission';

    /**
     * `ots.central:<something>` naming a mode the middleware does not offer
     * (tasks T9 and T12). The alias takes one optional argument — `guest` or
     * `pending` — and a misspelling of it must fail closed: read as a bare
     * `ots.central` it would silently become a stricter rule on a sign-in screen,
     * which is a screen nobody could then reach, and read as `guest` it would
     * silently become a looser one on a screen that wanted an identity or a
     * pending second factor. No guess is safe, so none is made.
     */
    case UnknownCentralMode = 'unknown-central-mode';

    /**
     * `ots.practice:<something>` naming a mode the middleware does not offer
     * (task T10). The alias takes one optional argument — `guest` — and a
     * misspelling of it must fail closed for the reason
     * {@see UnknownCentralMode} gives, which applies here with the consequences
     * swapped round: read as a bare `ots.practice` it would silently ask a
     * handoff route for the identity the handoff is about to create, and read as
     * `guest` it would silently open a practice page to anybody who can reach
     * the host.
     */
    case UnknownPracticeMode = 'unknown-practice-mode';

    /**
     * One line for the log and for the checker's failure message. It names the
     * defect and what to do, and it names no identity, no tenant and no role.
     */
    public function reason(): string
    {
        return match ($this) {
            self::Missing => 'declares no access rule. Every route declares exactly one of '
                .'ots.public, ots.central, ots.practice or ots.can:<permission>.',
            self::Several => 'declares more than one access rule. Exactly one of ots.public, '
                .'ots.central, ots.practice or ots.can:<permission>, never two.',
            self::PermissionNameMissing => 'declares ots.can with no permission name.',
            self::SeveralPermissionNames => 'declares ots.can with more than one permission name. '
                .'One route, one permission.',
            self::UnregisteredPermission => 'declares a permission the installed code does not offer.',
            self::UnknownCentralMode => 'declares ots.central with a mode it does not offer. The alias takes '
                .'no argument, or one of the arguments guest and pending.',
            self::UnknownPracticeMode => 'declares ots.practice with a mode it does not offer. The alias '
                .'takes no argument, or the argument guest.',
        };
    }
}
