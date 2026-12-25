<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use RuntimeException;

/**
 * A sign-in could not be recorded, so it did not happen (Phase 2 deliverable 3,
 * task T9).
 *
 * Thrown when the audit entry for an accepted password cannot be written.
 * `AGENTS.md` rule 18 puts a login in the list of actions that write an entry,
 * and `AuditLog` is explicit about what that means: "an audited change that
 * commits while its audit entry does not is exactly what rule 18 forbids, so the
 * caller must let the failure through". So the password was right, the platform
 * could not record that it was, and the honest outcome is that nothing happened:
 * no pending state is stored and the person is told the platform is unavailable.
 *
 * It is **not** answered with the sign-in refusal sentence. That sentence says
 * the details were wrong, which would be a lie, and it would send somebody to
 * retype a password that was correct.
 *
 * ## What it may say
 *
 * One sentence of this class's own. Never the driver's message, never a
 * SQLSTATE in the rendered page, never the address and never the identity id:
 * the page is read by a person who is not signed in, and an outage is not an
 * invitation to describe the platform's internals. The operator's copy is the
 * reported exception and the log, which carry
 * `OpenTibbStack\Core\Database\DriverDiagnosis`'s pair of codes.
 *
 * Internal (decision 0014 section 3) and mapped to a page in
 * `skeleton/bootstrap/app.php`, the shape
 * `OpenTibbStack\Core\Access\RouteDeclarationInvalid` already uses: which
 * exception becomes which page is the application's decision, and a core
 * exception that carried an HTTP status would decide the shape of an answer for
 * every surface, including a console command.
 */
final class SignInUnavailable extends RuntimeException
{
    /**
     * The message rendered to the person at the screen.
     */
    public const string MESSAGE = 'Signing in is temporarily unavailable. Nothing about the account was '
        .'changed. Try again shortly.';

    public static function auditFailed(): self
    {
        return new self(self::MESSAGE);
    }
}
