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
 * The handoff from central sign-in to a practice subdomain (Phase 2 deliverable
 * 3, decisions 0004 and 0024, task T10).
 *
 * Decision 0004: "Sign-in: once on a central domain, then a token hands off to
 * the tenant subdomain", and its rule for coders: the token "is single-use,
 * short-lived and bound to one user and one tenant". This contract is how an
 * application reaches that mechanism, and it is the **only** name an application
 * may use for it (decision 0014 section 2) — every class behind it is internal.
 *
 * ## Four legs, four methods
 *
 * The handoff is four requests across two hosts, because the token is bound to
 * the browser and binding needs the practice host to have put something in its
 * own session *before* the token exists (decision 0024 section 3). Each method
 * below is one leg, and the application does nothing between them but redirect.
 *
 *  1. {@see start()} — on a central host. The person has chosen a practice.
 *  2. {@see arrive()} — on the practice host. Nobody is signed in there yet.
 *  3. {@see issue()} — back on a central host. The token is minted here.
 *  4. {@see enter()} — on the practice host. The token is spent and the person
 *     is signed in.
 *
 * ## And the way out
 *
 * {@see leave()} is not a fifth leg of the handoff: it is the other end of it,
 * the sign-out of a session the exchange created. It is here rather than on
 * `VerifiesCredentials` because what makes it different from an ordinary
 * sign-out is a fact only the handoff holds — which central host this browser
 * came from — and that fact has to be read before the session that holds it is
 * ended.
 *
 * ## Origins, never paths
 *
 * Every method answers an **origin** — `https://demo.ots.test` — and never a
 * URL with a path on it. The paths are the application's own routes and core
 * does not know them; an implementation that built one would be core naming an
 * app route. The application appends its path and its query, and the query
 * values it needs are returned alongside the origin.
 *
 * Always `https`, never the scheme the request arrived on. There is no
 * legitimate http handoff: the token crosses two hosts in a form body. This is
 * the call decision 0021 section 3 already made for the passkey origin.
 *
 * ## What an implementation takes from the application, and what it must not
 *
 * It takes a membership id in leg 1, a host name in legs 1 and 2, a browser
 * handle in leg 3 and a token in leg 4 — and nothing else. In particular it
 * takes **no tenant id and no identity id, ever**: both are resolved on the
 * server, the first from the membership row and afterwards from the token row,
 * and a client that could name either could name somebody else's
 * (AGENTS.md rule 17). The handle in leg 3 is the one value that makes the
 * round trip through a URL, and it is validated rather than trusted.
 *
 * ## Refusals say nothing
 *
 * Every refusal is `null`, or `entered: false`, and carries no reason. A reason
 * handed to a caller is a reason a template eventually renders, and the whole
 * point of the one sentence an application shows is that a stranger cannot learn
 * from it which practices exist or who belongs to them (decision 0024 section
 * 8).
 *
 * Published API (decision 0014 section 1). Changing a signature here needs a
 * proposal.
 */
interface HandsOffToTenant
{
    /**
     * Leg 1, on a central host: the person has chosen a practice.
     *
     * Resolves the membership, admits it, remembers the practice in the central
     * session, and answers where to send the browser.
     *
     * @param  int  $membershipId  An `identity_tenant` row id from the request
     *                             body. The implementation refuses unless that
     *                             row's identity is the signed-in one, so there
     *                             is nothing here to enumerate that is not
     *                             already the requester's own.
     * @param  string  $centralHost  The host this request arrived on, so that
     *                               leg 3 comes back to it: a central session is
     *                               host-only, and somebody signed in on one
     *                               central host has no session on another. A
     *                               host that is not a configured central host,
     *                               or is one that cannot hand off, is
     *                               **refused** here with the same `null` every
     *                               other cause answers: a handoff that cannot
     *                               be finished is not started, and it is not
     *                               silently moved to the canonical host, which
     *                               is a host this browser may hold no session
     *                               on. The canonical host is the fallback on
     *                               legs 2 and 4, where the alternative is an
     *                               open redirect rather than a refusal.
     * @return string|null The practice origin to redirect to, or null for every
     *                     refusal.
     */
    public function start(int $membershipId, string $centralHost): ?string;

    /**
     * Leg 2, on the practice host: mint the browser handle.
     *
     * Writes a fresh handle into this host's own session, replacing any handle
     * it already held, and answers where to send the browser and what to carry.
     *
     * Reaches no database and admits nothing: at this point the practice host
     * knows only that somebody arrived.
     *
     * The answer is the central origin to send the browser back to, and the
     * handle to carry in the query when it goes.
     *
     * @param  string|null  $centralHost  The central host leg 1 passed along, or
     *                                    null when nothing did. Accepted only if
     *                                    it is a configured central host that
     *                                    may hand off; otherwise the canonical
     *                                    central host is used, so a host
     *                                    somebody put in the query cannot become
     *                                    a redirect target.
     * @return array{origin: string, handle: string}
     */
    public function arrive(?string $centralHost): array;

    /**
     * Leg 3, on a central host: mint the token.
     *
     * Admits the practice again — legs 1 and 3 are two requests and a practice
     * can be suspended between them — writes the token row bound to this
     * identity, this practice and this handle, audits the issue, and forgets the
     * remembered practice so that a reload mints nothing.
     *
     * The token is in the returned value and in exactly one response after it.
     * Never render it twice, never put it in a URL, and send
     * `Cache-Control: no-store` on the response that carries it.
     *
     * The answer is the practice origin to post the token to, and the token, or
     * null for every refusal.
     *
     * @param  string  $browserHandle  The handle from leg 2, as the query
     *                                 carries it. Validated here; a value that
     *                                 is not a handle is a refusal.
     * @return array{origin: string, token: string}|null
     */
    public function issue(string $browserHandle): ?array;

    /**
     * Leg 4, on the practice host: spend the token and sign the person in.
     *
     * Verifies the token, checks it against the handle this host's session
     * holds, admits the practice a second time under a lock on the identity row,
     * spends the token with one conditional statement, audits the exchange, and
     * only then calls the guard.
     *
     * The handle is read from the session by the implementation and is never
     * passed in: a handle an application could hand over is a handle a request
     * could hand over.
     *
     * Three answers. `entered` true: somebody is signed in on this host and the
     * application decides where to send them. `entered` false with a
     * `refusal_origin`: redirect the browser to that central origin, because
     * this browser did leg 2 here and is owed an answer. `entered` false with
     * null: answer the neutral not-found page, which is what a stranger gets.
     *
     * @param  string  $token  The token from the request body.
     * @return array{entered: bool, refusal_origin: ?string}
     */
    public function enter(#[SensitiveParameter] string $token): array;

    /**
     * Leave a practice: end this host's session, audited, and answer where the
     * browser goes.
     *
     * For a sign-out control **on a practice host**. It ends the session the
     * exchange created, writes the sign-out audit entry — carrying the practice,
     * because the one record of somebody leaving a practice has to name it — and
     * answers the central origin to send the browser to afterwards.
     *
     * The origin is the central host this browser arrived from, which the
     * practice session has been holding since leg 2, and the canonical central
     * host when it holds none or holds one that cannot hand off. That value is
     * read **before** the session is ended, because ending it is what throws it
     * away.
     *
     * Safe to call when nothing was signed in: it answers the same origin and
     * says nothing about what it found, for the reason the central sign-out
     * gives.
     *
     * It ends **one** session, on **one** host. Somebody who has entered three
     * practices holds four sessions and this ends the one the request arrived on;
     * ending the others needs a session index and is not in Phase 2.
     *
     * @return string The central origin to redirect to. Never null: there is
     *                always a central host to go back to, and a refusal has
     *                nothing to refuse.
     */
    public function leave(): string;
}
