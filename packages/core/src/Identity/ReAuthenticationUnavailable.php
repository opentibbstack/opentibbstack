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
 * A re-authentication could not be recorded, so it did not happen (Phase 2
 * deliverable 13, decision 0026 section 13, task T17 PR B).
 *
 * {@see SignInUnavailable}'s shape, with its own sentence. Thrown when the audit
 * entry for an accepted factor cannot be written, when the conditional write
 * beside it cannot be made, and when the signed-in account cannot be read at all.
 * `AGENTS.md` rule 18 and `AuditLog` are explicit: an audited change that commits
 * while its entry does not is what the rule forbids, so the caller must let the
 * failure through and nothing is recorded.
 *
 * ## Why it is not `SignInUnavailable`
 *
 * That sentence says "Signing in is temporarily unavailable", which is false for
 * somebody who is already signed in and reading it from a page inside the
 * platform. Its docblock is explicit that the sentence must not send anybody to
 * retype something that was correct, and the same reasoning applies here one
 * step further in: the factor was right, the platform could not record that it
 * was, and the honest outcome is that nothing happened.
 *
 * ## What it may say
 *
 * One sentence of this class's own. Never the driver's message, never a SQLSTATE
 * in the rendered page, never the identity id and never anything about which
 * credentials the account holds. The operator's copy is the reported exception
 * and the log, which carry
 * `OpenTibbStack\Core\Database\DriverDiagnosis`'s pair of codes.
 *
 * Internal (decision 0014 section 3) and mapped to a page in
 * `skeleton/bootstrap/app.php`, the shape `SignInUnavailable` and
 * `OpenTibbStack\Core\Access\RouteDeclarationInvalid` already use: which
 * exception becomes which page is the application's decision, and a core
 * exception that carried an HTTP status would decide the shape of an answer for
 * every surface.
 */
final class ReAuthenticationUnavailable extends RuntimeException
{
    /**
     * The message rendered to the person at the screen.
     */
    public const string MESSAGE = 'Confirming is temporarily unavailable. Nothing about the account was '
        .'changed. Try again shortly.';

    public static function auditFailed(): self
    {
        return new self(self::MESSAGE);
    }
}
