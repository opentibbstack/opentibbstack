<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Identity;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use OpenTibbStack\Core\Tenancy\NeutralNotFound;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where a browser goes when its session has just been ended (Phase 2 deliverable
 * 13, decision 0026 sections 4 and 5, task T17).
 *
 * {@see EnforceSessionLifetime} decides *whether* a session ends; this decides
 * *what the browser is told*, so that one wording and one status cannot drift
 * apart between the two host classes.
 *
 * ## Why a page of its own, and not a flash message
 *
 * A sentence cannot be flashed across hosts: the practice host's session is the
 * one being thrown away, and the central host's session is a different session on
 * a different cookie (`Tenancy\SessionCookieScope`). And
 * neither existing page is right for both cases — `/account` needs an identity
 * that has just gone, and `/sign-in` with no explanation leaves somebody staring
 * at a form wondering what happened to their work. So one static page, declared
 * `ots.central:guest`, holding the sentence and a link onward.
 *
 * **Nothing is carried in the URL.** No `?next=`, no practice, no cause, no
 * identity — decision 0022's rule for the sign-in redirect, kept: a redirect
 * target in a URL is a redirect target somebody can tamper with, and a cause in a
 * URL is a cause in a browser history and a referrer header.
 *
 * ## 303, and what that means for a POST
 *
 * `303 See Other` rather than 302, because the request being answered may be a
 * POST: 303 tells every browser to follow it with a GET, which is what a static
 * page has to be reached by. A 302 is permitted to repeat the method, and
 * repeating a POST against a page that does not accept one would turn a timed-out
 * form submission into a 405.
 *
 * ## A request that expects JSON gets 401
 *
 * A redirect to an HTML page is not an answer an API client can use. 401 is the
 * honest status — the request was refused because nobody is authenticated any
 * more — and it carries the same sentence, so the wording cannot differ by
 * client. This is deliberately not the neutral page's shape: the neutral page
 * answers "there is nothing here", and there is something here; what there is not
 * is a session.
 *
 * Internal (decision 0014 section 3).
 */
final readonly class SessionEnded
{
    /**
     * The one sentence, for every cause and both host classes.
     *
     * It names no cause. An idle timeout, an absolute timeout, a credential
     * change and a session with no stamp at all read identically: a person can
     * act on none of the four differently, and a sentence that named the cause
     * would say on a practice host which of them it was.
     */
    public const string MESSAGE = 'Your session has ended. Please sign in again.';

    /**
     * The route the browser is sent to.
     */
    public const string ROUTE = 'ots.session-ended';

    /**
     * @param  Closure(): ?string  $url  The page's path, as a relative URL so a
     *                                   redirect on a central host stays on the
     *                                   host the request arrived on, or null when
     *                                   no such route is registered — an
     *                                   application may have replaced it, and a
     *                                   missing route must fail closed rather
     *                                   than throw out of middleware
     *                                   (`Access\CentralRoute`'s rule).
     */
    public function __construct(
        private Closure $url,
        private NeutralNotFound $notFound,
    ) {}

    /**
     * The answer for a request whose session has just been ended.
     *
     * @param  string|null  $origin  The central origin to send a **practice**
     *                               host's browser back to, resolved from OTS's
     *                               own configured host list before the session
     *                               was ended, and never from the request. Null
     *                               on a central host, where the redirect is
     *                               relative.
     */
    public function response(Request $request, ?string $origin): Response
    {
        if ($request->expectsJson()) {
            return new JsonResponse(
                ['message' => self::MESSAGE],
                Response::HTTP_UNAUTHORIZED,
                ['Cache-Control' => 'no-store, private'],
            );
        }

        $path = ($this->url)();

        if ($path === null) {
            return $this->notFound->response($request);
        }

        return new RedirectResponse(
            ($origin ?? '').$path,
            Response::HTTP_SEE_OTHER,
            ['Cache-Control' => 'no-store, private'],
        );
    }
}
