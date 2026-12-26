<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use OpenTibbStack\Core\Contracts\ChoosesSecondFactor;
use OpenTibbStack\Core\Contracts\VerifiesCredentials;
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
        ChoosesSecondFactor $landing,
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
        // Task T12 built one and task T13 built the other, so this sends the
        // person to whichever their account can actually use. Where that is comes
        // from the server, from the pending state `verify()` has just stored, and
        // never from input: see `OpenTibbStack\Core\Identity\SecondFactorLanding`
        // for the table it implements.
        //
        // A redirect rather than a rendered page, so that a reload of the second
        // factor is a reload of that screen and not a repost of a password. The
        // one exception is the dead end below, which has no screen to reload.
        return $this->landing($landing);
    }

    /**
     * The page a passed second factor lands on.
     *
     * A route of its own because a passkey ceremony answers JSON — only
     * JavaScript can submit one — so the page needs somewhere to send the
     * browser. The authenticator screens render the same view in place, for the
     * reason task T12 gives.
     *
     * It is served to any pending session, including one that has not passed a
     * factor: saying "you have not finished" to somebody who reached it by typing
     * the URL would be a second shape of answer for a case the sentence on the
     * page already covers, and nothing on it is a capability.
     */
    public function secondFactor(): View
    {
        return view('auth.second-factor-done');
    }

    /**
     * Send the person to the screen their account can use, or render the dead
     * end.
     *
     * Every slug the contract publishes today has an arm. The default arm is for
     * a slug a later version of core adds — task T14's recovery codes will add
     * one — and it answers with the sign-in screen rather than guessing: a
     * destination this application does not know is a screen it does not have,
     * and routing somebody to a plausible-looking wrong one is worse than
     * starting them again. The contract says in terms that an unrecognised slug
     * must be refused and never defaulted into another destination.
     */
    private function landing(ChoosesSecondFactor $landing): RedirectResponse|Response
    {
        return match ($landing->destination()) {
            ChoosesSecondFactor::DESTINATION_ENROL_TOTP => redirect()->route('ots.sign-in.totp.enrol'),
            ChoosesSecondFactor::DESTINATION_TOTP => redirect()->route('ots.sign-in.totp'),
            ChoosesSecondFactor::DESTINATION_PASSKEY => redirect()->route('ots.sign-in.passkey'),
            // Rendered in place, not redirected: neither is a screen somebody can
            // do anything on, so neither gets a URL of its own.
            ChoosesSecondFactor::DESTINATION_WRONG_HOST => response()->view('auth.passkey-wrong-host', [
                'canonical' => $landing->canonicalHost(),
                'totp' => $landing->offersTotp(),
            ]),
            ChoosesSecondFactor::DESTINATION_UNAVAILABLE => response()->view('auth.second-factor-unavailable'),
            default => redirect()->route('ots.sign-in'),
        };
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
