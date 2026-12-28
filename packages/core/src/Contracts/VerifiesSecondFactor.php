<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Contracts;

use SensitiveParameter;

/**
 * Enrols and checks the time-based second factor of the session that is waiting
 * for one (Phase 2 deliverable 5, decision 0020, task T12).
 *
 * The published way in to the second factor, and the only part of it an
 * application may name. The implementation,
 * `OpenTibbStack\Core\Identity\VerifyTotp`, is a core internal (decision 0014
 * section 3), and so are the table, the session keys, the step window and the
 * audit actions — a code screen is a view and a route, and everything underneath
 * it is a decision the framework makes in one place on the server (AGENTS.md
 * rules 16 and 17).
 *
 * ## Every method acts on the session, and takes no identity
 *
 * Which account is being enrolled or checked is read on the server, from the
 * "password verified, second factor pending" state that
 * `OpenTibbStack\Core\Identity\PendingSecondFactor` holds. There is deliberately
 * no identity parameter anywhere below: a caller that could name an account
 * could name somebody else's (AGENTS.md rule 17). With no pending session every
 * method answers as if there were nothing enrolled — but no route reaches that
 * far, because the screens declare `ots.central:pending` and the middleware
 * refuses first.
 *
 * ## What a true answer means, and what it does not
 *
 * The code was correct, it had not been used before, and the session has been
 * marked as having passed its second factor. It does **not** mean anybody is
 * signed in. There is still no `Auth::login()` anywhere: task T14 is the task
 * that authenticates somebody, and it does so by reading the two session marks
 * this and task T9 leave behind. `$request->user()` stays null until then, so
 * every access rule task T7 built still refuses, with no second enforcement
 * surface to keep in step.
 *
 * ## Refusals carry no reason, and cost the same
 *
 * `verify()` answers a bool. No factor enrolled, a factor whose enrolment was
 * never confirmed, a code that is not six digits, a wrong code and a correct
 * code that has already been used all answer `false`, in the same bytes and for
 * the same number of code computations. A reason handed to the caller is a
 * reason a template will eventually render.
 */
interface VerifiesSecondFactor
{
    /**
     * Whether this session's account has a confirmed time-based factor.
     *
     * What the sign-in screen asks to decide which page to send somebody to:
     * the enrolment screen, or the code screen. False for no row at all and for
     * a row whose enrolment was never confirmed, because neither can answer a
     * code.
     */
    public function isEnrolled(): bool;

    /**
     * Begin enrolment, and return what the screen has to show, or null when
     * there is nothing to enrol.
     *
     * Creates the secret on the first call and returns the **same** secret on
     * every later call while enrolment is still unconfirmed, so that reloading
     * the page does not silently break an authenticator the person has already
     * added.
     *
     * Null means the account already holds a confirmed factor. Re-enrolment is a
     * credential change and is not a Phase 2 operation; the caller sends the
     * person to the code screen instead.
     *
     * The returned `secret`, `uri` and `qr` are **credentials**, all three on
     * the same terms: the QR image is the URI, which carries the secret, so a
     * photograph of it enrols an authenticator app exactly as the typed key
     * does. Render them and nothing else: never log them, never put them in an
     * exception message, a cache key or a queue payload (AGENTS.md rule 11), and
     * send `Cache-Control: no-store` on any response that carries any of them
     * (decision 0020).
     *
     * `qr` is null when the image could not be made, for any reason. That is not
     * an error the caller handles: the screen then shows the key and the URI as
     * text, which is how enrolment worked before task T12a, and every
     * authenticator app accepts a typed key.
     *
     * ## What the three values are
     *
     * `secret` is the Base32 secret with no padding. `uri` is the `otpauth://`
     * provisioning URI. `qr` is the image **as data**: `size` is the SVG
     * `viewBox` extent in module units, including a four-module quiet zone on
     * every side, and `path` is SVG path data. Data and not markup, so that the
     * template renders it with ordinary escaped output (AGENTS.md rule 22).
     *
     * A plain array shape rather than a published value class: values that are
     * only ever rendered need no behaviour, and a new published class is a new
     * frozen surface (decision 0014).
     *
     * @return array{secret: string, uri: string, qr: array{size: int, path: string}|null}|null
     */
    public function beginEnrolment(): ?array;

    /**
     * Finish enrolment with one code from the authenticator app.
     *
     * True: the code matched the pending secret, enrolment is confirmed, and the
     * session has been marked as having passed its second factor. False:
     * refused, for a reason the caller is never told — including when the
     * account already holds a confirmed factor, which this never re-confirms.
     *
     * @param  string  $code  Exactly as typed. ASCII spaces are stripped and the
     *                        rest must be six ASCII digits; anything else is
     *                        refused at the same cost as a wrong code. Never
     *                        logged, never put in a message, never audited.
     */
    public function confirmEnrolment(#[SensitiveParameter] string $code): bool;

    /**
     * Check one code against a confirmed factor.
     *
     * True: the code was correct, it had not been used before, and the session
     * has been marked as having passed its second factor. False: refused. Costs
     * the same number of code computations either way.
     *
     * @param  string  $code  Exactly as typed, on the same terms as
     *                        {@see confirmEnrolment()}.
     */
    public function verify(#[SensitiveParameter] string $code): bool;
}
