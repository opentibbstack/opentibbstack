<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use OpenTibbStack\Core\Contracts\VerifiesCredentials;
use OpenTibbStack\Core\Contracts\VerifiesSecondFactor;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Central sign-in (Phase 2 deliverable 3, decision 0004, task T9).
 *
 * Deliberately thin. Everything that decides anything — which account types may
 * sign in, how long a refusal takes, what is audited, what the session is left
 * holding — is behind `OpenTibbStack\Core\Contracts\VerifiesCredentials`, in
 * core, on the server. This class renders two pages and coerces the request
 * body.
 *
 * It names the contract and not the implementation, because an app layer may
 * depend on `CorePublic` and never on `CoreInternal` (decision 0014 section 4).
 * That is also why the refusal carries no reason here to render: see the
 * contract.
 *
 * ## The three routes declare `ots.central:guest`
 *
 * Not `ots.public`, which enforces nothing at all — including no host rule — so
 * a sign-in page declared public would also answer on every practice subdomain.
 * `ots.central:guest` is the central host rule with the identity requirement
 * lifted, which is exactly what a sign-in screen is.
 *
 * ## No redirect after a refusal
 *
 * A refusal is rendered in place. A redirect would need either a flashed message
 * (which differs per cause the moment somebody adds one) or a query parameter
 * (which is a URL a stranger can read and share), and the whole point of this
 * screen is that every refusal looks the same.
 *
 * Success **is** a redirect, to the second factor (task T12). Which of the two
 * second-factor screens is resolved on the server and never from input. It does
 * say whether this account has already enrolled — and that is not withheld,
 * because the only person who can see it is somebody who has just produced the
 * account's password, and the enrol and code screens are separate URLs either
 * way. A redirect also means that reloading the second factor is a reload of
 * that screen rather than a repost of a password.
 */
final class SignInController extends Controller
{
    /**
     * The one sentence every refusal answers with.
     *
     * One sentence for five causes — an address no account holds, a wrong
     * password, an account with no password yet, a stored value that is not a
     * hash, and an account type that may not sign in — because a different
     * sentence per cause is how a stranger learns which addresses hold accounts.
     * It names no practice (decision 0015), no account state and no platform.
     */
    public const string REFUSAL = 'Those sign-in details are not correct.';

    /**
     * The status every refusal answers with.
     *
     * 422 rather than 200: the request was well formed and what it asked for was
     * refused, and a crawler or a scripted client should not read a refused
     * sign-in as a successful page.
     */
    public const int REFUSAL_STATUS = SymfonyResponse::HTTP_UNPROCESSABLE_ENTITY;

    /**
     * The sign-in form.
     *
     * Rendered for everybody who reaches it, including somebody who already
     * holds a session: "you are already signed in" is a statement about an
     * account that the person at the keyboard may not be, and sending them
     * somewhere else would be a redirect this screen has no destination for.
     */
    public function show(): View
    {
        return view('auth.sign-in');
    }

    /**
     * One attempt.
     *
     * An existing session is thrown away **first**, so that an attempt from a
     * signed-in browser is an ordinary anonymous attempt: it costs the same one
     * hash, it answers the same way, and a wrong password does not leave the
     * previous session standing.
     */
    public function store(
        Request $request,
        VerifiesCredentials $credentials,
        VerifiesSecondFactor $factor,
    ): RedirectResponse|Response {
        if ($request->user() !== null) {
            Auth::logout();

            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        // Coerced, not validated: `email[]=x` arrives as an array, and a
        // validation error would be a sixth, differently shaped answer that says
        // the input was malformed. An empty string is refused by the same path as
        // a wrong password, at the same cost.
        $verified = $credentials->verify(
            $this->string($request, 'email'),
            $this->string($request, 'password'),
        );

        if (! $verified) {
            return response()->view(
                'auth.sign-in',
                ['refusal' => self::REFUSAL],
                self::REFUSAL_STATUS,
            );
        }

        // Task T9 rendered a page here saying the second step was not available.
        // Task T12 built it, so this redirects to it instead: the code screen for
        // an account that has already enrolled, the enrolment screen for one
        // that has not. Which of the two is resolved on the server, from the
        // pending state that `verify()` has just stored, and never from input.
        //
        // A redirect rather than a rendered page, so that a reload of the second
        // factor is a reload of that screen and not a repost of a password.
        return redirect()->route(
            $factor->isEnrolled() ? 'ots.sign-in.totp' : 'ots.sign-in.totp.enrol',
        );
    }

    /**
     * Sign out.
     *
     * POST, never GET: a GET sign-out can be triggered from an `<img>` tag on
     * any page on the internet. It answers the same way whether or not anything
     * was signed in, because whether a session existed is not something to
     * report back.
     */
    public function destroy(VerifiesCredentials $credentials): RedirectResponse
    {
        $credentials->signOut();

        return redirect()->route('ots.sign-in');
    }

    /**
     * One field of the request body as a string, whatever arrived.
     */
    private function string(Request $request, string $field): string
    {
        $value = $request->input($field);

        return is_string($value) ? $value : '';
    }
}
