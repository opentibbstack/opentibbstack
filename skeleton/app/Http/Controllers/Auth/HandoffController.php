<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OpenTibbStack\Core\Contracts\HandsOffToTenant;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The two central legs of the handoff (Phase 2 deliverable 3, decision 0024,
 * task T10 PR B).
 *
 * Legs 1 and 3 run on a central host; legs 2 and 4 are
 * `App\Http\Controllers\PracticeController`, on the practice host. Everything
 * that decides anything is behind
 * `OpenTibbStack\Core\Contracts\HandsOffToTenant` — which membership this is,
 * whether the pairing is admitted, what the token is, what is audited. This class
 * reads the request, appends a path to the origin core answers with, and renders
 * two pages.
 *
 * It names the contract and not the implementation, because an app layer may
 * depend on `CorePublic` and never on `CoreInternal` (decision 0014 section 4).
 *
 * ## Both routes declare the bare `ots.central`
 *
 * An identity, and no current practice. Not `guest`: a handoff starts from a
 * signed-in central session and there is nothing for a stranger to start.
 * `ots.practice` is the other host's rule and refuses here by design.
 *
 * ## Paths, because core answers origins
 *
 * Core answers `https://demo.ots.test` and never a URL with a path: the paths are
 * this application's own routes and core does not know them (see the contract).
 * So the three paths this class appends are constants here, beside the two query
 * keys the legs carry, and the practice controller names the same constants
 * rather than spelling a second copy of either.
 *
 * `redirect()->away()` rather than `->to()`, because the target is another host
 * and `to()` would resolve a path against this one. The status is **303** and not
 * 302: leg 1 is a POST and 303 is the status that says "fetch the next one with
 * GET", which is what both browsers and the specification mean by it.
 *
 * ## What the responses carry
 *
 * `Referrer-Policy: no-referrer` on both, and on both practice legs. Leg 2 and
 * leg 3 carry a browser handle in a query string, and a `Referer` would copy it
 * into the access log of whatever the next page loads from. The exchange carries
 * a token in a body; the landing page carries nothing, and gets the header anyway
 * so that the four legs are one rule rather than four decisions.
 *
 * `Cache-Control: no-store` on the issue page, which is the one response in OTS
 * that ever carries a handoff token — decision 0023 section 3's rule for any
 * response carrying a credential, as the recovery codes and the authenticator
 * secret already follow.
 *
 * Both refusals carry it too, from task T11 on, because a refusal re-renders the
 * account page and that page now lists practice names. That is the same header
 * for a different reason — personal data rather than a credential — and it is set
 * in one place, {@see AccountPage::accountResponse()}.
 *
 * ## Every refusal is the account page, with one sentence
 *
 * Rendered in place with 422, never redirected: a redirect would need a flashed
 * message or a query parameter, and both are ways for one cause to start looking
 * different from another. The sentence is one constant for every cause — a
 * membership that is somebody else's, an account that may not sign in, a
 * suspended practice, an exited one, a central host that cannot hand off, a
 * handle that is not a handle, a stale credential version — and the sentence
 * names no practice, no subdomain, no state and no account (decision 0024
 * section 8). The list under it is the one the person was already looking at, so
 * from task T11 it carries their own practices' names; nothing in the response
 * says which entry was refused, or why, and every cause renders the same bytes.
 */
final class HandoffController extends Controller
{
    use AccountPage;

    /**
     * The one sentence every refusal of either leg answers with.
     *
     * Beside `SignInController::REFUSAL` and for its reason: a different
     * sentence per cause is how a stranger learns which practices exist and who
     * belongs to them.
     */
    public const string REFUSAL = 'That practice is not available.';

    /**
     * The status every refusal answers with.
     *
     * 422, as the sign-in refusal does: the request was well formed and what it
     * asked for was refused.
     */
    public const int REFUSAL_STATUS = SymfonyResponse::HTTP_UNPROCESSABLE_ENTITY;

    /**
     * The field each form on the account page posts, and leg 1 reads: an
     * `identity_tenant` row id.
     *
     * A membership and never a tenant id or a subdomain. The server reads that
     * row and refuses unless its identity is the signed-in one, so there is
     * nothing here to enumerate that is not already the requester's own, and the
     * practice is never named by the client at all (AGENTS.md rule 17, decision
     * 0024 section 8).
     */
    public const string MEMBERSHIP_FIELD = 'membership';

    /**
     * The field the issue page posts the token in, and leg 4 reads.
     *
     * A POST body and never a query string: a query puts a credential in the
     * practice host's access log, in the `Referer` of every sub-resource on the
     * page that answers it, and in browser history (decision 0024 section 4).
     *
     * It is declared on this side because this is the side that renders the form,
     * and `App\Http\Controllers\PracticeController` reads it from here rather
     * than spelling a second copy — a field name held in two places is how a form
     * starts posting something nothing reads.
     */
    public const string TOKEN_FIELD = 'token';

    /**
     * The query key leg 1 carries the central host in, and leg 2 reads.
     *
     * The practice host has to know which central host to send the browser back
     * to, because a central session cookie is host-only. The value is validated
     * against the configured central hosts by core and is never trusted: it is
     * the open-redirect check decision 0024 section 8 describes.
     */
    public const string CENTRAL_PARAM = 'central';

    /**
     * The query key leg 2 carries the browser handle in, and leg 3 reads.
     *
     * A secret while it is live, and this is the one URL it travels in — the
     * residual decision 0024 section 3 states and MASTERPLAN carries.
     */
    public const string HANDLE_PARAM = 'handle';

    /**
     * The practice path legs 1 and 3 send the browser to: the arrival leg, and
     * then the exchange.
     */
    public const string PRACTICE_ENTER_PATH = '/practice/enter';

    /**
     * The central path leg 2 sends the browser back to.
     */
    public const string ISSUE_PATH = '/handoff/issue';

    /**
     * The central path a person returns to, on refusal from the practice host
     * and after signing out of one.
     */
    public const string ACCOUNT_PATH = '/account';

    /**
     * The header every leg of the handoff sends.
     */
    public const string NO_REFERRER = 'no-referrer';

    /**
     * The header the one response carrying a token sends, and the one the
     * account page and both refusals send for carrying practice names.
     */
    public const string NO_STORE = 'no-store';

    /**
     * The status every leg redirects with.
     */
    public const int SEE_OTHER = SymfonyResponse::HTTP_SEE_OTHER;

    /**
     * Leg 1, on a central host: the person has chosen a practice.
     *
     * A POST, because it writes: core remembers the chosen practice in the
     * central session so that leg 3 does not take it from a query. A GET that did
     * that could be triggered from an `<img>` tag, exactly as a GET sign-out
     * could.
     *
     * The host this request arrived on is passed along so that leg 3 comes back
     * to it. It is read from the request rather than from configuration because
     * that is the fact in question — which central host holds this session — and
     * core refuses it if it is not a configured central host that may hand off.
     */
    public function start(Request $request, HandsOffToTenant $handoff): RedirectResponse|Response
    {
        $origin = $handoff->start($this->membershipId($request), $request->getHost());

        if ($origin === null) {
            return $this->refusal($request);
        }

        return $this->noReferrer(redirect()->away(
            $origin.self::PRACTICE_ENTER_PATH.'?'.http_build_query([
                self::CENTRAL_PARAM => $request->getHost(),
            ]),
            self::SEE_OTHER,
        ));
    }

    /**
     * Leg 3, on a central host: mint the token and post it onward.
     *
     * A GET, and it mints a credential, which is the one place in OTS that pair
     * appears. It is what the shape of the flow asks for: leg 2 is a redirect
     * from another host and a redirect cannot be a POST. What makes it safe is
     * that the token is bound to the handle this GET carries — a handle minted on
     * the practice host, into the practice host's own session, before the token
     * existed — so a GET somebody else triggers mints nothing they can spend. A
     * reload mints nothing either: core forgets the remembered practice on
     * success.
     *
     * The page posts the token to the practice host. The token appears in this
     * one response and never again, never in a URL and never in a second render.
     */
    public function issue(Request $request, HandsOffToTenant $handoff): Response
    {
        $issued = $handoff->issue($this->string($request->query(self::HANDLE_PARAM)));

        if ($issued === null) {
            return $this->refusal($request);
        }

        return $this->noReferrer(
            response()
                ->view('auth.handoff', [
                    'action' => $issued['origin'].self::PRACTICE_ENTER_PATH,
                    'field' => self::TOKEN_FIELD,
                    'token' => $issued['token'],
                ])
                ->header('Cache-Control', self::NO_STORE)
        );
    }

    /**
     * The account page, re-rendered with the one sentence.
     *
     * The same view the account route serves, with the same data and through the
     * same {@see AccountPage::accountResponse()}, so the refusal is the page the
     * person was already looking at and not a screen of its own — and so that it
     * carries the same `Cache-Control: no-store` the page does, now that the list
     * on it carries practice names (task T11).
     */
    private function refusal(Request $request): Response
    {
        return $this->noReferrer(
            $this->accountResponse($request, self::REFUSAL, self::REFUSAL_STATUS)
        );
    }

    /**
     * One header, on every response either leg makes.
     *
     * @template T of RedirectResponse|Response
     *
     * @param  T  $response
     * @return T
     */
    private function noReferrer(RedirectResponse|Response $response): RedirectResponse|Response
    {
        $response->headers->set('Referrer-Policy', self::NO_REFERRER);

        return $response;
    }

    /**
     * The membership id the body named, as an int.
     *
     * Coerced, not validated: `membership[]=1` arrives as an array and a
     * validation error would be a second, differently shaped answer that says the
     * input was malformed. Anything that is not a whole number becomes 0, which
     * matches no row and is refused by the same path as a membership belonging to
     * somebody else, with the same sentence.
     */
    private function membershipId(Request $request): int
    {
        $value = $request->input(self::MEMBERSHIP_FIELD);

        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && ctype_digit($value) ? (int) $value : 0;
    }

    /**
     * One query value as a string, whatever arrived.
     */
    private function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
