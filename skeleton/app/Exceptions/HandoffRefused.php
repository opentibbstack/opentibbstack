<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A handoff exchange that gets the neutral not-found page (Phase 2 deliverable
 * 3, decision 0024 section 6, task T10).
 *
 * One cause, and only one: `POST /practice/enter` arrived on a practice host
 * from a browser holding **no live browser handle**, so it did not do the
 * arrival leg here, or did it too long ago. Decision 0024 section 6 says that
 * request is answered byte for byte as a host the platform has never heard of
 * answers — "every refusal there is `NeutralNotFound::response()`" — and a
 * browser that *does* hold a live handle is redirected instead, which is the
 * controller's own answer and never this.
 *
 * ## Why an exception, and why an app one
 *
 * The page is `OpenTibbStack\Core\Tenancy\NeutralNotFound`, which is a core
 * internal: an application may depend on `CorePublic` and never on
 * `CoreInternal` (decision 0014 section 4), and
 * `tests/Architecture/RoutesConfigCoreInternalTest.php` holds a reviewed list of
 * the few files that may name one — `bootstrap/app.php` is on it for exactly
 * this class, and no controller is. So the controller throws this, and
 * `bootstrap/app.php` renders it through the same `NeutralNotFound::response()`
 * call the host gate makes. The body and the status are therefore the same by
 * construction rather than by a copy somebody keeps in step.
 *
 * The headers are not quite: see the render rule in `bootstrap/app.php` and
 * `tests/Feature/Identity/HandoffNeutralBytesTest.php` for the one difference
 * and why it is accepted.
 *
 * ## It carries nothing, and it is never reported
 *
 * No token, no selector, no browser handle, no identity, no tenant and no
 * previous exception (AGENTS.md rules 11 and 12): there is nothing about this
 * refusal worth recording and everything about it is a secret or a stranger's
 * input. The message is a constant.
 *
 * `bootstrap/app.php` registers it as **not reported**, and that is a security
 * property rather than tidiness: the path is an unauthenticated POST exempt from
 * the CSRF check, so anybody on the internet can produce this exception as fast
 * as they can send requests, and a reported exception is a log a stranger can
 * fill. Task T18 owns the record of a refused attempt and the rate limit that
 * bounds it.
 */
final class HandoffRefused extends RuntimeException
{
    /**
     * The one message, which nothing renders: the response is the neutral page
     * and the neutral page says nothing.
     */
    public const string MESSAGE = 'The handoff exchange was refused.';

    /**
     * The one way to make one, so that no caller can attach a reason to it.
     */
    public static function neutrally(): self
    {
        return new self(self::MESSAGE);
    }
}
