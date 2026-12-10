<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace OpenTibbStack\Core\Tenancy;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The one answer a request that holds no tenant gets (Phase 1 deliverable 2,
 * task T5).
 *
 * ## One response for every cause
 *
 * An unknown subdomain, a reserved one, a malformed one, several labels below
 * the central domain, a host outside the central domain, a missing Host header
 * and a tenant-only route reached on the central host all produce the same
 * status, the same body bytes and the same headers. A test proves the bytes are
 * identical.
 *
 * That is the point of the page, not a convenience. Different answers per cause
 * turn the platform into an oracle: an attacker who can tell "no such practice"
 * from "that name is reserved" from "that practice exists but you are on the
 * wrong host" can enumerate the practices on the platform, and a practice list
 * is commercially sensitive and, for a specialist clinic, close to a patient
 * list.
 *
 * The page therefore says nothing. It does not echo the host, does not name the
 * platform or the product, does not name a tenant, carries no link, no logo and
 * no support address, and loads nothing from a third party (AGENTS.md rule 31).
 * It does not even say that the problem was the host, because that distinction
 * is itself an answer.
 *
 * ## Why the markup is a constant and not a view
 *
 * Three reasons, in order of weight:
 *
 *  1. Byte-identity is guaranteed by construction. A view carries a layout, a
 *     theme and whatever an application later puts in them, and keeping two
 *     renders identical across causes becomes a promise maintained by hand.
 *  2. It renders when the application is unhealthy. This is the page a request
 *     reaches when the central database is unreachable, and it must not need
 *     the view cache, the filesystem or a compiled template to answer.
 *  3. Core must not depend on the UI package (decision 0014 section 4:
 *     `Ui` may depend on `CorePublic`, never the reverse), so this page could
 *     not use the OTS component set anyway, and a second styling layer in core
 *     is exactly the kind of thing that later gets reached for from elsewhere.
 *
 * The trade is that an application cannot restyle it. Publishing an overridable
 * error view is a public contract and belongs with the admin screens in Phase 5.
 *
 * ## HTML and JSON
 *
 * A request that asks for JSON gets JSON. The identity promise is across causes
 * within one shape, not across shapes: HTML and JSON differ from each other on
 * purpose, and both say the same nothing.
 *
 * ## The third page: a suspended practice (task T10)
 *
 * Decision 0008 describes `suspended` as "offline with a notice page", so
 * {@see suspended()} is that page. It is here rather than in a class of its own
 * because it has to be the same kind of page as the other two: no view, no
 * theme, no third-party asset, one renderer, and renderable when the application
 * is unhealthy.
 *
 * It says nothing a stranger could use. **No practice name** (decision 0015), no
 * platform name, no link, no support address, and not the word "suspended"
 * either — a practice that has stopped paying does not need that on a public
 * page, and a reader who needs to know is told by the people who suspended it.
 *
 * It is a 503, not a 404: the practice exists and may come back, and
 * `Retry-After` makes a crawler and an uptime check back off. The cost is that
 * the status tells a stranger this subdomain resolves to something, which the
 * neutral 404 deliberately does not — an oracle 0008 accepts by asking for a
 * notice page at all. `exited` therefore keeps the neutral 404 rather than
 * getting a page of its own: a practice that has left the platform stops
 * confirming it was ever on it.
 *
 * ## No session, no cookie
 *
 * This response is returned from the global ResolveTenant middleware, before
 * the session is started and before any cookie is queued, and the tenant route
 * middleware is ordered ahead of StartSession for the same reason. A stranger
 * on an unknown host is never given a session to fill or a cookie to carry.
 *
 * Internal (decision 0014 section 3).
 */
final class NeutralNotFound
{
    /**
     * The not-found page, in full. Deliberately short, deliberately dull.
     */
    private const string NOT_FOUND_HTML = <<<'HTML'
        <!doctype html>
        <html lang="en">
        <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <title>Not found</title>
        <style>
        html{background:#f4f4f5;color:#27272a;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem}
        main{max-width:30rem;text-align:center}
        h1{font-size:1.5rem;font-weight:600;margin:0 0 .5rem}
        p{margin:0;color:#52525b}
        </style>
        </head>
        <body>
        <main>
        <h1>Not found</h1>
        <p>This address does not exist. Check the address and try again.</p>
        </main>
        </body>
        </html>
        HTML;

    /**
     * The service-unavailable page. Same shape, different statement: this one
     * says come back, not that nothing is here.
     */
    private const string UNAVAILABLE_HTML = <<<'HTML'
        <!doctype html>
        <html lang="en">
        <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <title>Temporarily unavailable</title>
        <style>
        html{background:#f4f4f5;color:#27272a;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem}
        main{max-width:30rem;text-align:center}
        h1{font-size:1.5rem;font-weight:600;margin:0 0 .5rem}
        p{margin:0;color:#52525b}
        </style>
        </head>
        <body>
        <main>
        <h1>Temporarily unavailable</h1>
        <p>This service cannot answer right now. Try again shortly.</p>
        </main>
        </body>
        </html>
        HTML;

    /**
     * The notice page for a suspended practice (decision 0008, task T10).
     *
     * Same shape as the other two, and it names nothing: not the practice, not
     * the platform, not the reason. "This service is not available" is the whole
     * statement.
     */
    private const string SUSPENDED_HTML = <<<'HTML'
        <!doctype html>
        <html lang="en">
        <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <title>Not available</title>
        <style>
        html{background:#f4f4f5;color:#27272a;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem}
        main{max-width:30rem;text-align:center}
        h1{font-size:1.5rem;font-weight:600;margin:0 0 .5rem}
        p{margin:0;color:#52525b}
        </style>
        </head>
        <body>
        <main>
        <h1>Not available</h1>
        <p>This service is not available. Please contact the practice directly.</p>
        </main>
        </body>
        </html>
        HTML;

    /**
     * The not-found message for a JSON request. One sentence, no cause.
     */
    private const string NOT_FOUND_MESSAGE = 'Not found.';

    private const string UNAVAILABLE_MESSAGE = 'Temporarily unavailable.';

    private const string SUSPENDED_MESSAGE = 'Not available.';

    /**
     * The neutral not-found, whatever the cause.
     */
    public function response(Request $request): SymfonyResponse
    {
        return $this->render(
            $request,
            SymfonyResponse::HTTP_NOT_FOUND,
            self::NOT_FOUND_HTML,
            self::NOT_FOUND_MESSAGE,
        );
    }

    /**
     * The fail-closed answer when the landlord database cannot be reached.
     *
     * A 503 and not a 404: an outage is not a statement that a practice does
     * not exist. Retry-After is set so a crawler and a health checker both back
     * off rather than hammering a database that is already struggling.
     */
    public function unavailable(Request $request): SymfonyResponse
    {
        $response = $this->render(
            $request,
            SymfonyResponse::HTTP_SERVICE_UNAVAILABLE,
            self::UNAVAILABLE_HTML,
            self::UNAVAILABLE_MESSAGE,
        );

        $response->headers->set('Retry-After', '60');

        return $response;
    }

    /**
     * The notice page a suspended practice's host answers with (decision 0008,
     * task T10).
     *
     * A 503 with `Retry-After`, for the reasons in the class docblock. Returned
     * from the host gate before routing, so a suspended practice starts no
     * session, sets no cookie, reaches no route and runs no login.
     */
    public function suspended(Request $request): SymfonyResponse
    {
        $response = $this->render(
            $request,
            SymfonyResponse::HTTP_SERVICE_UNAVAILABLE,
            self::SUSPENDED_HTML,
            self::SUSPENDED_MESSAGE,
        );

        $response->headers->set('Retry-After', '3600');

        return $response;
    }

    /**
     * One renderer for all three pages, so that none can drift into carrying a
     * header the others do not.
     */
    private function render(Request $request, int $status, string $html, string $message): SymfonyResponse
    {
        $headers = [
            // Never cached: a shared cache that kept this page would serve it
            // to a tenant whose subdomain started working a minute later.
            // `private` is spelled out because Symfony's header bag adds it to
            // any Cache-Control that names neither `public` nor `private`, and
            // a header the framework rewrites behind the code is a header
            // nobody can assert on.
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
        ];

        if ($request->expectsJson()) {
            return new JsonResponse(['message' => $message], $status, $headers);
        }

        return new Response($html, $status, $headers + ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
