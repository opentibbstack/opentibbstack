<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\HandoffRefused;
use App\Http\Controllers\Auth\HandoffController;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use OpenTibbStack\Core\Contracts\HandsOffToTenant;

/**
 * Inside a practice (Phase 2 deliverable 3, decision 0024, task T10 PR B).
 *
 * The two practice-host legs of the handoff — the arrival that mints the browser
 * handle and the exchange that spends the token — plus the page somebody lands on
 * afterwards and the control that takes them out again.
 * {@see HandoffController} is the other two legs, on a central host.
 *
 * Everything that decides anything is behind
 * `OpenTibbStack\Core\Contracts\HandsOffToTenant`: this class reads one field,
 * appends a path to an origin core answers with, and renders one page. It names
 * the contract and not the implementation (decision 0014 section 4).
 *
 * ## Two declarations, and the difference is load bearing
 *
 *  - The two handoff legs declare `ots.practice:guest` — a current practice, and
 *    an identity is optional. The exchange is the request that **creates** the
 *    identity on this host, so a declaration that asked for one could never be
 *    satisfied.
 *  - The landing page and sign-out declare the bare `ots.practice` — a current
 *    practice, an identity, **and** a membership of it. Not a permission: a
 *    landing page or a sign-out control behind one is a page somebody whose role
 *    changed cannot reach, which turns a role edit into a lockout (decision 0024
 *    section 5).
 *
 * Whatever the mode, the practice check is first: a practice path asked for on a
 * central host, on another practice's host or on a host nobody has heard of
 * answers the neutral not-found page, from the middleware, before this class.
 *
 * ## Three answers to an exchange, and only the handle decides which
 *
 * Decision 0024 section 6. `entered`: the person is signed in here and goes to
 * the landing page. `entered` false **with** a refusal origin: this browser did
 * the arrival leg on this host a moment ago and is owed an answer, so it goes back
 * to the central host it came from, where the account page says the one sentence.
 * `entered` false **without** one: the neutral not-found page, which is what a
 * stranger gets — a token that was spent, one that expired, one nobody issued and
 * a value that is not a token at all are one answer, because telling a dead token
 * from an unknown one would say that the dead one was real.
 *
 * That page is `OpenTibbStack\Core\Tenancy\NeutralNotFound`, a core internal this
 * layer may not name (decision 0014 section 4), so the refusal is
 * {@see HandoffRefused} and `bootstrap/app.php` renders it through the same call
 * the host gate makes. The one way the two answers differ is the session cookies
 * this one carries, which that file and
 * `tests/Feature/Identity/HandoffNeutralBytesTest.php` both state.
 *
 * ## The exchange is the one path in OTS exempt from the CSRF check
 *
 * It has to be: the form is served by the **central** host, which cannot read
 * this host's CSRF token and must never be able to. What replaces it is the
 * browser handle — a random value in this host's own session, bound to a token
 * that is single use and dead in a minute (decision 0024 section 6). Sign-out is
 * **not** exempt and carries an ordinary token: the page that submits it is served
 * by this host.
 */
final class PracticeController extends Controller
{
    /**
     * Leg 2, on the practice host: mint the browser handle.
     *
     * Nobody is signed in here and nothing is admitted: at this point the practice
     * host knows only that somebody arrived. Core writes a fresh handle into this
     * host's own session, replacing any it held, and answers the central origin to
     * send the browser back to.
     *
     * A GET that writes to its own session, which is not a GET with a side effect
     * on anything a person owns: what it writes is a value that means "this
     * browser is in a handoff on this host", and a second arrival simply replaces
     * the first, which is the binding working as decision 0024 section 3 intends.
     */
    public function arrive(Request $request, HandsOffToTenant $handoff): RedirectResponse
    {
        $arrival = $handoff->arrive($this->query($request, HandoffController::CENTRAL_PARAM));

        return $this->noReferrer(redirect()->away(
            $arrival['origin'].HandoffController::ISSUE_PATH.'?'.http_build_query([
                HandoffController::HANDLE_PARAM => $arrival['handle'],
            ]),
            HandoffController::SEE_OTHER,
        ));
    }

    /**
     * Leg 4, on the practice host: spend the token.
     *
     * The handle is read from the session by core and is never passed in: a handle
     * an application could hand over is a handle a request could hand over.
     *
     * @throws HandoffRefused when this browser holds no live handle, which is
     *                        answered with the neutral not-found page.
     */
    public function enter(Request $request, HandsOffToTenant $handoff): RedirectResponse
    {
        // The field the issue page posted, read from the side that renders that
        // form so there is one spelling of it.
        $outcome = $handoff->enter($this->string($request->input(HandoffController::TOKEN_FIELD)));

        if ($outcome['entered']) {
            return $this->noReferrer(
                redirect()->route('ots.practice.home', [], HandoffController::SEE_OTHER)
            );
        }

        $origin = $outcome['refusal_origin'];

        if ($origin === null) {
            // Not a redirect and not a sentence: a stranger learns nothing, not
            // even that this subdomain resolves to a practice.
            throw HandoffRefused::neutrally();
        }

        return $this->noReferrer(redirect()->away(
            $origin.HandoffController::ACCOUNT_PATH,
            HandoffController::SEE_OTHER,
        ));
    }

    /**
     * Where somebody who has entered a practice lands.
     *
     * Deliberately one sentence and a sign-out button, like the account page it
     * came from. It names no practice (decision 0015) and no subdomain, no
     * address, no account type and no role: everything on it is true of everybody
     * who can reach it, so nothing on it is a fact about the person reading it.
     * What a practice's screens actually are is Phase 5.
     */
    public function show(): View
    {
        return view('practice.landing');
    }

    /**
     * Leave this practice.
     *
     * A POST, never a GET: a GET sign-out can be triggered from an `<img>` tag on
     * any page on the internet.
     *
     * Core ends **this host's** session, audits it with the practice on the entry,
     * and answers the central origin to return to — the host this browser came
     * from, which it holds a session on, and the canonical central host when the
     * session holds none. Somebody who has entered three practices still holds
     * three other sessions: sign-out everywhere needs a session index and is task
     * T17's.
     */
    public function destroy(HandsOffToTenant $handoff): RedirectResponse
    {
        return $this->noReferrer(redirect()->away(
            $handoff->leave().HandoffController::ACCOUNT_PATH,
            HandoffController::SEE_OTHER,
        ));
    }

    /**
     * One header, on every leg of the handoff.
     */
    private function noReferrer(RedirectResponse $response): RedirectResponse
    {
        $response->headers->set('Referrer-Policy', HandoffController::NO_REFERRER);

        return $response;
    }

    /**
     * One query value as a string, or null when nothing arrived.
     *
     * Null rather than an empty string, because that is what the contract takes
     * for "nothing passed one along", and core answers it with the canonical
     * central host rather than with a refusal.
     */
    private function query(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : null;
    }

    /**
     * One field of the request body as a string, whatever arrived.
     *
     * Coerced, not validated: `token[]=x` arrives as an array, and a validation
     * error would be a differently shaped answer that says the input was
     * malformed. An empty string is refused by the same path as a token nobody
     * issued.
     */
    private function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
